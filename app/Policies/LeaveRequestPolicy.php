<?php

namespace App\Policies;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\Team;
use App\Models\User;
use App\Support\Hr\HrAccess;
use Illuminate\Auth\Access\Response;

/**
 * Leave inherits the employee's sensitivity; the `reason` can carry health information.
 * Roles are defined once, in HrAccess:
 *   admin:    sees everything including reasons, decides requests, deletes, records leave
 *             on behalf of anyone.
 *   manager:  sees who is off and when (dates, status) but not the reason or type.
 *   self:     sees and requests only their own leave, and cancels their own pending request.
 *
 * Deciding is separated from requesting where the business has someone to separate it between: nobody decides
 * leave that is about themselves while another admin exists to decide it.
 *
 * Owner decision, 2026-12-08 (audit finding HR-25), replacing the earlier "always a second admin" rule:
 *   - leave an admin records on behalf of another employee is that employee's leave, not the admin's, so the
 *     admin who recorded it may decide it;
 *   - in a business with exactly one admin there is nobody else, so that admin decides their own leave. Each such
 *     decision is written to the audit log as `leave_request.own_decided_by_sole_admin`.
 */
class LeaveRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return HrAccess::current($user)?->canListEmployees() ?? false;
    }

    public function view(User $user, LeaveRequest $leaveRequest): bool
    {
        $access = HrAccess::forTeamId($user, $leaveRequest->team_id);

        return $access !== null && ($access->isAdmin() || $access->isManager() || $this->isSubject($access, $leaveRequest));
    }

    /** The free-text reason (and the leave type, which can be as revealing). */
    public function viewReason(User $user, LeaveRequest $leaveRequest): bool
    {
        $access = HrAccess::forTeamId($user, $leaveRequest->team_id);

        return $access !== null && ($access->isAdmin() || $this->isSubject($access, $leaveRequest));
    }

    /** Opens the "request leave" form: admins (for anyone) and linked employees (for themselves). */
    public function create(User $user): bool
    {
        $access = HrAccess::current($user);

        return $access !== null && ($access->isAdmin() || ($access->employee() !== null && $access->employee()->status !== 'terminated'));
    }

    /** May file a request for this employee. */
    public function createFor(User $user, Employee $employee): bool
    {
        $access = HrAccess::forTeamId($user, $employee->team_id);

        if ($access === null) {
            return false;
        }

        if ($employee->status === 'terminated') {
            return false;
        }

        return $access->isAdmin() || $access->isSubject($employee);
    }

    /** Approve or deny. */
    public function decide(User $user, LeaveRequest $leaveRequest): Response
    {
        $access = HrAccess::forTeamId($user, $leaveRequest->team_id);

        if ($access === null || ! $access->isAdmin()) {
            return Response::deny();
        }

        if ($this->isSubject($access, $leaveRequest) && ! self::isSoleAdmin($access->team())) {
            return Response::deny('You cannot decide your own leave request. Another admin decides it.');
        }

        return Response::allow();
    }

    /** The person deciding is the employee the leave is for, which only a business's single admin may do. */
    public function decidesOwn(User $user, LeaveRequest $leaveRequest): bool
    {
        $access = HrAccess::forTeamId($user, $leaveRequest->team_id);

        return $access !== null && $this->isSubject($access, $leaveRequest);
    }

    /** One admin in all: the owner, with nobody else holding the admin role. */
    private static function isSoleAdmin(Team $team): bool
    {
        return $team->users()->wherePivot('role', 'admin')->where('users.id', '!=', $team->user_id)->doesntExist();
    }

    /**
     * EA-7 (F-06): an HR administrator takes back leave that was already approved (plans change, or it was approved in
     * error). The same rule as deciding it.
     */
    public function revoke(User $user, LeaveRequest $leaveRequest): bool
    {
        return $leaveRequest->status === LeaveRequest::STATUS_APPROVED && $this->decide($user, $leaveRequest)->allowed();
    }

    /** The employee withdraws their own request while it is still pending. */
    public function cancel(User $user, LeaveRequest $leaveRequest): bool
    {
        $access = HrAccess::forTeamId($user, $leaveRequest->team_id);

        return $access !== null && $leaveRequest->isPending() && $this->isSubject($access, $leaveRequest);
    }

    public function delete(User $user, LeaveRequest $leaveRequest): bool
    {
        return HrAccess::forTeamId($user, $leaveRequest->team_id)?->isAdmin() ?? false;
    }

    private function isSubject(HrAccess $access, LeaveRequest $leaveRequest): bool
    {
        $mine = $access->employee();

        return $mine !== null && $mine->id === $leaveRequest->employee_id;
    }
}
