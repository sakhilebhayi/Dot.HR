<?php

namespace App\Actions\Jetstream;

use App\Models\Team;
use App\Services\Hr\Audit;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\Contracts\DeletesTeams;

class DeleteTeam implements DeletesTeams
{
    /**
     * Delete the given team.
     *
     * EA-2 (D-02): checked here as well as in TeamPolicy, because account deletion calls this directly for every team the
     * person owns. A team holding employment records, or a company linked to InfoDot, is refused; anything else is removed
     * and the removal is on the audit trail.
     */
    public function delete(Team $team): void
    {
        if ($team->isInfoDotCompany() || $team->holdsHrRecords()) {
            throw ValidationException::withMessages([
                'team' => [__(':team holds employment records, which are kept for their retention period, so it cannot be deleted here.', ['team' => $team->name])],
            ]);
        }

        Audit::record('team.deleted', $team, [], [], $team->id);

        $team->purge();
    }
}
