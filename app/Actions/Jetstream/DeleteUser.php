<?php

namespace App\Actions\Jetstream;

use App\Models\Team;
use App\Models\User;
use App\Support\TakeTurns;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\Contracts\DeletesTeams;
use Laravel\Jetstream\Contracts\DeletesUsers;

class DeleteUser implements DeletesUsers
{
    /**
     * Create a new action instance.
     */
    public function __construct(protected DeletesTeams $deletesTeams) {}

    /**
     * Delete the given user.
     */
    public function delete(User $user): void
    {
        // EA-2 (D-02): an account that owns a business holding employment records is not deleted with it: those records
        // outlive the account. Refused before anything is removed.
        $kept = $user->ownedTeams->first(fn (Team $team) => $team->isInfoDotCompany() || $team->holdsHrRecords());
        if ($kept !== null) {
            throw ValidationException::withMessages([
                'password' => [__('You own :team, which holds employment records that must be kept. Hand it to another administrator or ask Dot.HR support to close it first.', ['team' => $kept->name])],
            ]);
        }

        TakeTurns::on($user, function () use ($user) {
            // One of the people leaving a company at a time, or it could be handed to someone who is just leaving too.
            DB::table('teams')->whereIn('id', $user->unsetRelation('teams')->unsetRelation('ownedTeams')->allTeams()->pluck('id')->all())->orderBy('id')->lockForUpdate()->pluck('id');

            $this->deleteTeams($user);
            $user->deleteProfilePhoto();
            $user->tokens->each->delete();
            $user->delete();
        }, $user);
    }

    /**
     * Delete the teams and team associations attached to the user.
     */
    protected function deleteTeams(User $user): void
    {
        $user->teams()->detach();

        $user->ownedTeams->each(function (Team $team) {
            $this->deletesTeams->delete($team);
        });
    }
}
