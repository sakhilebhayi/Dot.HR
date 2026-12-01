<?php

namespace App\Policies;

use App\Models\Team;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class TeamPolicy
{
    use HandlesAuthorization;

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Team $team): bool
    {
        return $user->belongsToTeam($team);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        // EA-1 (T-04): under InfoDot sign-in, companies are made in InfoDot and arrive here by the team sync.
        return ! config('dotsso.enabled');
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Team $team): bool
    {
        return $user->ownsTeam($team);
    }

    /**
     * Determine whether the user can add team members.
     */
    public function addTeamMember(User $user, Team $team): bool
    {
        return $user->ownsTeam($team) && ! $this->managedByInfoDot($team);
    }

    /**
     * Determine whether the user can update team member permissions.
     */
    public function updateTeamMember(User $user, Team $team): bool
    {
        return $user->ownsTeam($team) && ! $this->managedByInfoDot($team);
    }

    /**
     * Determine whether the user can remove team members.
     */
    public function removeTeamMember(User $user, Team $team): bool
    {
        return $user->ownsTeam($team) && ! $this->managedByInfoDot($team);
    }

    /**
     * EA-1 (T-02): a company linked to InfoDot has its members and roles set in InfoDot only (the team sync and
     * RecheckCompanyMembership apply them here), so nobody can add, re-role or remove members locally, and a pending local
     * invitation cannot be accepted. A member may still leave (RemoveTeamMember allows yourself).
     */
    private function managedByInfoDot(Team $team): bool
    {
        return $team->isInfoDotCompany();
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Team $team): bool
    {
        // EA-2 (D-02): an InfoDot company is closed in InfoDot, and a team holding employment records is never deleted from
        // here (one click would remove every record the business must keep). Retention removes them in its own time.
        return $user->ownsTeam($team) && ! $team->isInfoDotCompany() && ! $team->holdsHrRecords();
    }
}
