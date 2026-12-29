<?php

namespace App\Actions\Privacy;

use App\Actions\Jetstream\DeleteTeam;
use App\Models\Employee;
use App\Models\Team;
use App\Models\User;
use App\Services\Hr\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * EA-3 (D-04, POPIA s24): erases a person's Dot.HR account, at their request (self-service, for people who sign in only
 * through InfoDot and so have no password to delete an account with) or an operator's (hr:erase-person).
 *
 * What is erased: the account's name, email address, InfoDot link, password, second factor and photo; their career profile,
 * job applications, sessions, tokens, notifications, grants and memberships; owned teams that hold no employment records.
 * The account row itself stays as an anonymous placeholder ("Erased person") because employers' records point at it (who
 * asked for leave, who wrote a review): removing it would either fail or take those records with it.
 *
 * What is kept: employment records an employer holds about them (BCEA s31 and other statutory retention). Those are only
 * unlinked from the account, and expire under the employer's retention period. A person who owns a business holding
 * employment records is refused: the business must be handed over or closed first.
 */
class ErasePerson
{
    public function __invoke(User $user): void
    {
        $kept = $user->ownedTeams()->get()->first(fn (Team $team) => $team->isInfoDotCompany() || $team->holdsHrRecords());
        if ($kept !== null) {
            throw ValidationException::withMessages([
                'erase' => ['You own '.$kept->name.', which holds employment records. Hand it to another administrator first.'],
            ]);
        }

        DB::transaction(function () use ($user) {
            Employee::withoutTeamScope(fn () => Employee::withTrashed()->where('user_id', $user->id)->get())
                ->each(fn (Employee $employee) => $employee->forceFill(['user_id' => null])->save()); // audited as employee.unlinked

            DB::table('professional_profiles')->where('user_id', $user->id)->delete(); // skills, entries, blocks follow
            DB::table('applications')->where('user_id', $user->id)->delete();          // notes, history, interviews, offers follow
            DB::table('hr_grants')->where('user_id', $user->id)->delete();
            DB::table('vacancy_hiring_managers')->where('user_id', $user->id)->delete();
            DB::table('team_user')->where('user_id', $user->id)->delete();
            // Letter for letter: MariaDB calls "jose@" and "josé@" the same, and the other person's rows stay.
            $address = strtoupper(bin2hex(mb_strtolower((string) $user->email)));
            DB::table('team_invitations')->whereRaw('hex(lower(email)) = ?', [$address])->delete();
            DB::table('password_reset_tokens')->whereRaw('hex(lower(email)) = ?', [$address])->delete();
            DB::table('notifications')->where('notifiable_type', $user->getMorphClass())->where('notifiable_id', $user->id)->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $user->tokens()->delete();
            $user->deleteProfilePhoto();

            $user->ownedTeams()->get()->each(fn (Team $team) => app(DeleteTeam::class)->delete($team));

            $user->forceFill([
                'name' => 'Erased person',
                'email' => 'erased-'.$user->id.'-'.Str::lower(Str::random(12)).'@erased.invalid',
                'email_verified_at' => null,
                'password' => Hash::make(Str::random(64)),
                'remember_token' => null,
                'infodot_user_uuid' => null,
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
                'current_team_id' => null,
            ])->save();

            Audit::record('person.erased', $user, [], [], null);
        });
    }
}
