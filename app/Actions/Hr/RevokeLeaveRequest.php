<?php

namespace App\Actions\Hr;

use App\Models\LeaveRequest;
use App\Models\User;
use App\Notifications\LifecycleNotification;
use App\Services\Hr\Audit;
use Illuminate\Support\Facades\DB;

/**
 * EA-7 (F-06): an HR administrator takes back leave that was approved. The request becomes cancelled (compare-and-set
 * from approved, so it races nothing), the days come back to the balance (balances count approved leave only), the
 * change is audited, and the person is told why under their bell. The reason is shown to them, never logged.
 */
class RevokeLeaveRequest
{
    /** @throws LeaveStateException */
    public function __invoke(User $actor, LeaveRequest $leaveRequest, string $reason): LeaveRequest
    {
        $revoked = DB::transaction(function () use ($actor, $leaveRequest): LeaveRequest {
            $moved = LeaveRequest::query()->whereKey($leaveRequest->id)->where('status', LeaveRequest::STATUS_APPROVED)
                ->update(['status' => LeaveRequest::STATUS_CANCELLED, 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'updated_at' => now()]);

            if ($moved !== 1) {
                throw new LeaveStateException('Only approved leave can be taken back.');
            }

            $fresh = LeaveRequest::query()->findOrFail($leaveRequest->id);
            Audit::record('leave.revoked', $fresh, ['status'], ['status' => ['from' => 'approved', 'to' => 'cancelled']]);

            return $fresh;
        });

        $person = LeaveRequest::withoutTeamScope(fn () => $revoked->employee?->user);
        if ($person !== null && $person->id !== $actor->id) {
            $person->notify(new LifecycleNotification(
                'Your approved leave was taken back',
                $revoked->typeLabel().', '.$revoked->start_date->format('j M').': '.trim($reason),
                route('leave-requests.show', $revoked),
            ));
        }

        return $revoked;
    }
}
