<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\EmployeeCertification;
use App\Models\LeaveRequest;
use App\Models\LifecycleChecklist;
use App\Models\Team;
use Carbon\CarbonInterface;
use Dot\Connect\Hub\Hub;
use Dot\Connect\Support\Connect;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Business workspace, W4: tells InfoDot, for each company linked to it, what in Dot.HR is waiting on its owners and admins: leave requests
 * nobody has decided, onboarding and offboarding checklists due or overdue, and certifications expired or expiring within
 * EmployeeCertification::SOON_DAYS. Every item is about a member of staff, so all of them go to the company's owners and admins only.
 *
 * Each report is the company's whole current set ("complete"): a request decided or a checklist finished drops out on the next run, and a
 * company with nothing waiting still reports, which tells InfoDot that Dot.HR is alive. Records are read per company, inside the explicit
 * team-scope bypass and filtered by team_id. Nothing runs while Dot Connect is off.
 */
class ReportActivityToInfoDot extends Command
{
    protected $signature = 'hr:report-activity';

    protected $description = 'Send each linked company\'s waiting HR work to its InfoDot workspace.';

    /** InfoDot takes at most this many items in one report. */
    private const LIMIT = 100;

    public function handle(Hub $hub): int
    {
        if (! Connect::enabled()) {
            $this->info('Dot Connect is off; nothing sent.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;

        Team::query()->where('personal_team', false)->whereNotNull('infodot_team_uuid')->orderBy('id')
            ->each(function (Team $team) use ($hub, &$sent, &$failed) {
                $items = Employee::withoutTeamScope(fn () => $this->items($team));

                try {
                    $response = $hub->request()->post('/activity', ['company' => $team->infodot_team_uuid, 'items' => $items, 'complete' => true]);
                } catch (\Throwable) {
                    $failed++;

                    return;
                }

                // 404: the company no longer holds Dot.HR on InfoDot, or does not exist there. Nothing to tell it.
                $response->successful() || $response->status() === 404 ? $sent++ : $failed++;
            });

        $this->info("Reported for {$sent} companies, {$failed} not reached.");

        return self::SUCCESS;
    }

    /** @return list<array<string, string>> */
    private function items(Team $team): array
    {
        $today = Carbon::today();
        $items = [];

        $leave = LeaveRequest::query()->where('team_id', $team->id)->where('status', LeaveRequest::STATUS_PENDING)
            ->whereHas('employee')->with('employee:id,first_name,last_name')->oldest()->limit(self::LIMIT)->get();

        foreach ($leave as $request) {
            $items[] = $this->item('leave-'.$request->id, 'Leave for '.$request->employee->fullName().', '.$this->span($request->start_date, $request->end_date),
                'Waiting for a decision', route('leave-requests.show', $request), $request->created_at ?? $today, 'high');
        }

        $checklists = LifecycleChecklist::query()->where('team_id', $team->id)->where('status', 'open')
            ->whereNotNull('due_on')->whereDate('due_on', '<=', $today)
            ->whereHas('employee')->with('employee:id,first_name,last_name')->orderBy('due_on')->limit(self::LIMIT)->get();

        foreach ($checklists as $checklist) {
            $overdue = $checklist->due_on->lt($today);
            $items[] = $this->item('lifecycle-'.$checklist->id, (LifecycleChecklist::PROCESSES[$checklist->process] ?? 'Checklist').' for '.$checklist->employee->fullName(),
                $overdue ? 'Overdue since '.$checklist->due_on->format('j M') : 'Due today', route('lifecycle.show', $checklist),
                $overdue ? $checklist->due_on->copy()->addDay() : $today, $overdue ? 'high' : 'normal');
        }

        $certifications = EmployeeCertification::query()->where('team_id', $team->id)
            ->whereNotNull('expires_on')->whereDate('expires_on', '<=', $today->copy()->addDays(EmployeeCertification::SOON_DAYS))
            ->whereHas('employee')->with('employee:id,first_name,last_name')->orderBy('expires_on')->limit(self::LIMIT)->get();

        foreach ($certifications as $certification) {
            $expired = $certification->expires_on->lt($today);
            $items[] = $this->item('certification-'.$certification->id, $certification->name.' for '.$certification->employee->fullName(),
                ($expired ? 'Expired on ' : 'Expires on ').$certification->expires_on->format('j M Y'), route('employees.show', $certification->employee),
                $expired ? $certification->expires_on : $certification->expires_on->copy()->subDays(EmployeeCertification::SOON_DAYS), $expired ? 'high' : 'normal');
        }

        return array_slice($items, 0, self::LIMIT);
    }

    /** @return array<string, string> */
    private function item(string $id, string $title, string $what, string $url, CarbonInterface $at, string $priority): array
    {
        return [
            'id' => $id, 'title' => mb_substr($title, 0, 160), 'what' => $what, 'url' => $url,
            'at' => ($at->isFuture() ? now() : $at)->toIso8601String(), 'priority' => $priority, 'audience' => 'approvers',
        ];
    }

    private function span(CarbonInterface $start, CarbonInterface $end): string
    {
        return $start->isSameDay($end) ? $start->format('j M') : $start->format('j M').' to '.$end->format('j M');
    }
}
