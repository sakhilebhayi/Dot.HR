<?php

namespace App\Actions\Hr;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\Shift;
use App\Models\User;
use App\Notifications\LifecycleNotification;
use App\Services\Hr\Audit;
use App\Services\Hr\LeaveBalance;
use App\Services\Hr\LeaveCalendar;
use App\Services\Notify\NotifyClient;
use App\Support\TakeTurns;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Approves or denies a leave request. Inside one transaction the row is locked and
 * re-read, and only a request that is still pending can be decided: two admins deciding
 * at once, or a double click, cannot flip a decision. Approving also re-checks the
 * balance against approved days only (this request is not counted twice), because other
 * requests may have been approved since it was filed.
 *
 * Who may decide (admin, never their own request) is LeaveRequestPolicy::decide, checked
 * by the caller before this runs.
 */
class DecideLeaveRequest
{
    public function __construct(private LeaveCalendar $calendar, private LeaveBalance $balances) {}

    /**
     * @param  'approved'|'denied'  $decision
     *
     * @throws LeaveStateException
     */
    public function __invoke(User $actor, LeaveRequest $leaveRequest, string $decision): LeaveRequest
    {
        $decided = TakeTurns::on($this->personOf($leaveRequest), function () use ($actor, $leaveRequest, $decision): LeaveRequest {
            // The person is held, as a new request and the roster do: two requests approved at once cannot both use the last days.
            $locked = LeaveRequest::whereKey($leaveRequest->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isPending()) {
                throw new LeaveStateException('This request was already '.$locked->status.' and cannot be changed.');
            }

            if ($decision === LeaveRequest::STATUS_APPROVED) {
                $this->assertBalanceStillCovers($locked);
            }

            $locked->update([
                'status' => $decision,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
            ]);

            // A single admin deciding leave that is about themselves: allowed by LeaveRequestPolicy::decide, and
            // always on the record, inside the same transaction as the decision.
            if (Gate::forUser($actor)->check('decidesOwn', $locked)) {
                Audit::record('leave_request.own_decided_by_sole_admin', $locked, ['status'], ['status' => ['from' => LeaveRequest::STATUS_PENDING, 'to' => $decision]]);
            }

            return $locked;
        });

        // Only reached for a decision that was really made: a refused one threw above. The email to the
        // employee goes via Dot.Notify, queued after commit, and can never fail or slow the decision.
        app(NotifyClient::class)->leaveDecided($decided, $actor);

        // EA-5 (E-03): and a notice under the bell, so the person sees the outcome in Dot.HR even when their business has
        // no email set up. No teamId: the email above is the only email, so it is never sent twice.
        $person = LeaveRequest::withoutTeamScope(fn () => $decided->employee?->user);
        if ($person !== null && $person->id !== $actor->id) {
            $dates = $decided->start_date->equalTo($decided->end_date)
                ? $decided->start_date->format('j M')
                : $decided->start_date->format('j M').'–'.$decided->end_date->format('j M');
            $person->notify(new LifecycleNotification(
                $decision === LeaveRequest::STATUS_APPROVED ? 'Your leave was approved' : 'Your leave was not approved',
                $decided->typeLabel().', '.$dates.'.',
                route('leave-requests.show', $decided),
            ));
        }

        return $decided;
    }

    /**
     * EA-7 (F-11): shifts the person is rostered on during this leave, so the approver is told to re-roster them (the
     * roster already refuses new shifts during approved leave, but not the other way round).
     *
     * @return Collection<int, Shift>
     */
    public function rosterClashes(LeaveRequest $leaveRequest): Collection
    {
        return Shift::query()
            ->whereHas('employees', fn ($q) => $q->whereKey($leaveRequest->employee_id))
            ->where('starts_at', '<', $leaveRequest->end_date->copy()->addDay()->startOfDay())
            ->where('ends_at', '>', $leaveRequest->start_date->copy()->startOfDay())
            ->orderBy('starts_at')->get();
    }

    private function personOf(LeaveRequest $leaveRequest): Model
    {
        return Employee::withoutTeamScope(fn () => Employee::withTrashed()->find($leaveRequest->employee_id)) ?? $leaveRequest;
    }

    private function assertBalanceStillCovers(LeaveRequest $request): void
    {
        $type = $request->leaveType;
        $employee = $request->employee;

        if (! $type || ! $type->isTracked() || ! $type->enforce_balance) {
            return;
        }

        $cursor = CarbonImmutable::parse($request->start_date);
        $end = CarbonImmutable::parse($request->end_date);

        while ($cursor->lessThanOrEqualTo($end)) {
            [$yearStart, $yearEnd] = $this->balances->leaveYear($cursor);
            $needed = $this->calendar->workingDaysWithin($request->start_date, $request->end_date, $yearStart, $yearEnd, $request->half_day);
            $remaining = $this->balances->for($employee, $type, $cursor)->remaining;

            if ($needed > $remaining + 0.0001) {
                throw new LeaveStateException(sprintf(
                    'Cannot approve: %s day(s) requested but only %s of %s remain in the leave year starting %s. Deny it, or raise the entitlement first.',
                    rtrim(rtrim(number_format($needed, 1), '0'), '.'),
                    rtrim(rtrim(number_format(max(0.0, $remaining), 1), '0'), '.'),
                    $type->name,
                    $yearStart->format('j M Y'),
                ));
            }

            $cursor = $yearEnd->addDay();
        }
    }
}
