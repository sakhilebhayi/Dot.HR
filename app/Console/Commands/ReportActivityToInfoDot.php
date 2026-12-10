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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Business workspace, W4: tells InfoDot, for each company linked to it, what in Dot.HR is waiting on its owners and admins: leave requests
 * nobody has decided, onboarding and offboarding checklists due or overdue, and certifications expired or expiring within
 * EmployeeCertification::SOON_DAYS. Every item is about a member of staff, so all of them go to the company's owners and admins only.
 *
 * Each report is the company's whole current set ("complete"): a request decided or a checklist finished drops out on the next run, and a
 * company with nothing waiting still reports, which tells InfoDot that Dot.HR is alive. Records are read per company, inside the explicit
 * team-scope bypass and filtered by team_id. Nothing runs while Dot Connect is off.
 *
 * Digital office, O3: each item also says its kind and date (leave waiting: an approval by its first day; checklists: overdue or due today;
 * certifications: expired, or due soon by the day they expire), and each report carries the company's figures for its card (people, on
 * leave today, leave waiting, certificates to renew), for owners and admins only, and who is on leave today and until when, for staff whose
 * record is linked to an InfoDot account, so the People panel on InfoDot can say so.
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
                [$items, $summary, $away] = Employee::withoutTeamScope(fn () => [$this->items($team), $this->summary($team), $this->away($team)]);

                try {
                    $response = $hub->request()->post('/activity', ['company' => $team->infodot_team_uuid, 'items' => $items, 'complete' => true, 'summary' => $summary, 'away' => $away]);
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
                'Waiting for a decision', route('leave-requests.show', $request), $request->created_at ?? $today, 'high', 'approval', $request->start_date);
        }

        $checklists = LifecycleChecklist::query()->where('team_id', $team->id)->where('status', 'open')
            ->whereNotNull('due_on')->whereDate('due_on', '<=', $today)
            ->whereHas('employee')->with('employee:id,first_name,last_name')->orderBy('due_on')->limit(self::LIMIT)->get();

        foreach ($checklists as $checklist) {
            $overdue = $checklist->due_on->lt($today);
            $items[] = $this->item('lifecycle-'.$checklist->id, (LifecycleChecklist::PROCESSES[$checklist->process] ?? 'Checklist').' for '.$checklist->employee->fullName(),
                $overdue ? 'Overdue since '.$checklist->due_on->format('j M') : 'Due today', route('lifecycle.show', $checklist),
                $overdue ? $checklist->due_on->copy()->addDay() : $today, $overdue ? 'high' : 'normal', $overdue ? 'overdue' : 'due_today', $checklist->due_on);
        }

        $certifications = EmployeeCertification::query()->where('team_id', $team->id)
            ->whereNotNull('expires_on')->whereDate('expires_on', '<=', $today->copy()->addDays(EmployeeCertification::SOON_DAYS))
            ->whereHas('employee')->with('employee:id,first_name,last_name')->orderBy('expires_on')->limit(self::LIMIT)->get();

        foreach ($certifications as $certification) {
            $expired = $certification->expires_on->lt($today);
            $items[] = $this->item('certification-'.$certification->id, $certification->name.' for '.$certification->employee->fullName(),
                ($expired ? 'Expired on ' : 'Expires on ').$certification->expires_on->format('j M Y'), route('employees.show', $certification->employee),
                $expired ? $certification->expires_on : $certification->expires_on->copy()->subDays(EmployeeCertification::SOON_DAYS), $expired ? 'high' : 'normal',
                $expired ? 'overdue' : 'due_soon', $certification->expires_on);
        }

        return array_slice($items, 0, self::LIMIT);
    }

    /**
     * The company's figures for its card on InfoDot, for owners and admins only.
     *
     * @return list<array{label: string, count: int, tone: string, url: string, audience: string}>
     */
    private function summary(Team $team): array
    {
        $today = Carbon::today();
        $people = Employee::query()->where('team_id', $team->id)->where('status', '!=', 'terminated')->count();
        $onLeave = $this->onLeaveToday($team)->distinct()->count('employee_id');
        $waiting = LeaveRequest::query()->where('team_id', $team->id)->where('status', LeaveRequest::STATUS_PENDING)->whereHas('employee')->count();
        $renew = EmployeeCertification::query()->where('team_id', $team->id)->whereNotNull('expires_on')
            ->whereDate('expires_on', '<=', $today->copy()->addDays(EmployeeCertification::SOON_DAYS))->whereHas('employee')->count();

        return [
            ['label' => 'People', 'count' => $people, 'tone' => 'normal', 'url' => route('employees.index'), 'audience' => 'approvers'],
            ['label' => 'On leave today', 'count' => $onLeave, 'tone' => 'normal', 'url' => route('leave-requests.index'), 'audience' => 'approvers'],
            ['label' => 'Leave waiting', 'count' => $waiting, 'tone' => $waiting > 0 ? 'warning' : 'normal', 'url' => route('leave-requests.index'), 'audience' => 'approvers'],
            ['label' => 'Certificates to renew', 'count' => $renew, 'tone' => $renew > 0 ? 'attention' : 'normal', 'url' => route('employees.index'), 'audience' => 'approvers'],
        ];
    }

    /**
     * Staff on approved leave today whose record is linked to an InfoDot account, each with the last day of that leave.
     *
     * @return list<array{person: string, until: string}>
     */
    private function away(Team $team): array
    {
        return $this->onLeaveToday($team)->join('employees', 'employees.id', '=', 'leave_requests.employee_id')
            ->whereNotNull('employees.infodot_user_uuid')
            ->groupBy('employees.infodot_user_uuid')
            ->selectRaw('employees.infodot_user_uuid as person, max(leave_requests.end_date) as until')
            ->limit(500)->toBase()->get()
            ->map(fn ($row) => ['person' => (string) $row->person, 'until' => Carbon::parse($row->until)->toDateString()])
            ->values()->all();
    }

    /** @return Builder<LeaveRequest> */
    private function onLeaveToday(Team $team): Builder
    {
        $today = Carbon::today()->toDateString();

        return LeaveRequest::query()->where('leave_requests.team_id', $team->id)->where('leave_requests.status', LeaveRequest::STATUS_APPROVED)
            ->whereDate('leave_requests.start_date', '<=', $today)->whereDate('leave_requests.end_date', '>=', $today);
    }

    /** @return array<string, string> */
    private function item(string $id, string $title, string $what, string $url, CarbonInterface $at, string $priority, string $kind, CarbonInterface $due): array
    {
        return [
            'id' => $id, 'title' => mb_substr($title, 0, 160), 'what' => $what, 'url' => $url,
            'at' => ($at->isFuture() ? now() : $at)->toIso8601String(), 'priority' => $priority, 'audience' => 'approvers',
            'kind' => $kind, 'due' => $due->toDateString(),
        ];
    }

    private function span(CarbonInterface $start, CarbonInterface $end): string
    {
        return $start->isSameDay($end) ? $start->format('j M') : $start->format('j M').' to '.$end->format('j M');
    }
}
