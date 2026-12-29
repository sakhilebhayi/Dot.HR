<?php

namespace App\Actions\Ecosystem;

use App\Models\Team;
use App\Models\User;
use App\Services\Hr\Audit;
use App\Services\InfoDot\CompanyMembership;
use App\Support\TakeTurns;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Jetstream\Events\TeamMemberRemoved;

/**
 * EA-1 (T-01): company membership follows InfoDot on the enforced OIDC sign-in and while signed in, not only on the legacy
 * launch. For each company team a person belongs to here (a team linked to InfoDot, never their personal one), InfoDot is
 * asked whether they are still a member: if not, they leave the team here exactly as if a team admin had removed them; if
 * so, their role follows InfoDot's (SyncTeamsFromInfoDot::localRole). An unclear answer changes nothing. When the person who
 * left is the team's local owner, the team first passes to a remaining member InfoDot confirms as the company's owner or
 * admin; with nobody confirmed, nothing changes and it is logged. Every change is written to the HR audit log.
 *
 * Ported from Dot.Sheet's R-1 (live there since 2026-11-30); InfoDot answers `member=` on its companies read.
 */
class RecheckCompanyMembership
{
    /** At most this many members are asked about when looking for a new owner. */
    private const SUCCESSOR_CANDIDATES = 25;

    public function __construct(private CompanyMembership $membership) {}

    /** EA-9 (NEW-3): a "not a member" answer changes memberships only when a second one, at least this long after the first, confirms it. */
    private const CONFIRM_AFTER_SECONDS = 60;

    /**
     * EA-9: returns every company the person must not act in now: those they were removed from, and those InfoDot has
     * said once (not yet confirmed) they no longer belong to, or (as the local owner) that could not be handed to a
     * confirmed successor. Only a confirmed answer changes data; a blocked company is simply closed to them until InfoDot
     * says they are a member again.
     *
     * @param  Team|null  $only  check this team only (the current company, per request); every linked team when null
     * @return list<int> ids of the teams the person was removed from or is kept out of
     */
    public function __invoke(User $user, ?Team $only = null): array
    {
        $person = (string) $user->infodot_user_uuid;

        if ($person === '' || ! config('hr.entitlement_check', true)) {
            return [];
        }

        $teams = $only !== null ? collect([$only]) : $user->allTeams();
        $removed = [];

        foreach ($teams as $team) {
            if ($team->personal_team || blank($team->infodot_team_uuid) || ! $user->belongsToTeam($team)) {
                continue;
            }

            $answer = $this->membership->of((string) $team->infodot_team_uuid, $person);

            $pendingKey = 'infodot:not-member:'.$team->infodot_team_uuid.':'.$person;

            if ($answer['state'] === CompanyMembership::NOT_MEMBER) {
                $first = Cache::get($pendingKey);
                if (! is_int($first)) {
                    Cache::put($pendingKey, now()->getTimestamp(), 86400);
                }

                if (is_int($first) && now()->getTimestamp() - $first >= self::CONFIRM_AFTER_SECONDS) {
                    // Confirmed: membership changes. An owner with no confirmed successor keeps the row but stays shut out.
                    if ($team->user_id === $user->id ? $this->passOwnership($team, $user) : $this->remove($team, $user)) {
                        Cache::forget($pendingKey);
                    }
                }

                $removed[] = $team->id; // closed to them now, confirmed or not (NEW-2a, NEW-3)

                continue;
            }

            if ($answer['state'] === CompanyMembership::MEMBER) {
                Cache::forget($pendingKey); // a passing suspension is forgotten
            }

            if ($answer['state'] === CompanyMembership::MEMBER && $team->user_id !== $user->id) {
                $role = SyncTeamsFromInfoDot::localRole((string) $answer['role'], $answer['infodot_role']);
                $current = DB::table('team_user')->where('team_id', $team->id)->where('user_id', $user->id)->value('role');

                // An answer without the exact role cannot tell a manager from a member, so it never turns a member into a manager.
                if ($role === 'editor' && $current === 'viewer' && blank($answer['infodot_role'])) {
                    $role = 'viewer';
                }

                if ($current !== $role) {
                    $team->users()->updateExistingPivot($user->id, ['role' => $role]);
                    Audit::asSystem(fn () => Audit::record('membership.role_synced', $user, [], ['role' => ['from' => $current, 'to' => $role]], $team->id));
                }
            }
        }

        if ($removed !== []) {
            $user->refresh();
            $user->unsetRelation('teams')->unsetRelation('ownedTeams')->unsetRelation('currentTeam');
            $user->forgetHrEmployee();

            if ($user->current_team_id === null || in_array((int) $user->current_team_id, $removed, true)) {
                $personal = $user->ownedTeams()->where('personal_team', true)->first();
                $personal ? $user->switchTeam($personal) : $user->forceFill(['current_team_id' => null])->save();
                $user->unsetRelation('currentTeam');
            }
        }

        return $removed;
    }

    private function remove(Team $team, User $user): bool
    {
        $left = TakeTurns::fresh($team, function () use ($team, $user) {
            if ($team->user_id === $user->id || ! DB::table('team_user')->where('team_id', $team->id)->where('user_id', $user->id)->exists()) {
                return false; // removed on another screen, or handed the company a moment ago: the next check decides
            }
            $team->removeUser($user);

            return true;
        }, $user);
        if (! $left) {
            return false;
        }
        TeamMemberRemoved::dispatch($team, $user);
        Audit::asSystem(fn () => Audit::record('membership.revoked_by_infodot', $user, [], [], $team->id));
        Log::info('Removed from a company team: InfoDot no longer lists this person as a member.', ['team_id' => $team->id, 'user_id' => $user->id]);

        return true;
    }

    /**
     * Hands the team to the first remaining member InfoDot confirms as owner or admin (local admins asked first), then
     * removes the leaver. Returns false, changing nothing, when no one is confirmed.
     */
    private function passOwnership(Team $team, User $leaver): bool
    {
        $candidates = User::query()
            ->join('team_user', 'team_user.user_id', '=', 'users.id')
            ->where('team_user.team_id', $team->id)
            ->where('users.id', '!=', $leaver->id)
            ->whereNotNull('users.infodot_user_uuid')
            ->orderByRaw("case team_user.role when 'admin' then 0 when 'editor' then 1 else 2 end")
            ->orderBy('team_user.created_at')
            ->limit(self::SUCCESSOR_CANDIDATES)
            ->select('users.*')
            ->get();

        $successor = $candidates->first(function (User $candidate) use ($team) {
            $answer = $this->membership->of((string) $team->infodot_team_uuid, (string) $candidate->infodot_user_uuid);

            return $answer['state'] === CompanyMembership::MEMBER && in_array(strtolower((string) $answer['role']), ['owner', 'admin'], true);
        });

        if ($successor === null) {
            Log::warning('InfoDot says the local owner of a company team is no longer a member, and no remaining member is confirmed as its owner or admin; ownership is left as it is.', ['team_id' => $team->id, 'user_id' => $leaver->id]);

            return false;
        }

        $passed = TakeTurns::fresh($team, function () use ($team, $leaver, $successor) {
            if ($team->user_id !== $leaver->id || ! DB::table('team_user')->where('team_id', $team->id)->where('user_id', $successor->id)->exists()) {
                return false; // passed on already, or the successor has just left: the next check decides
            }
            $team->forceFill(['user_id' => $successor->id])->save();
            $team->users()->detach($successor->id); // an owner holds the team without a membership row

            return true;
        });
        if (! $passed) {
            return false;
        }
        TeamMemberRemoved::dispatch($team, $leaver);
        Audit::asSystem(fn () => Audit::record('membership.ownership_passed', $team, [], ['owner' => ['from' => $leaver->id, 'to' => $successor->id]], $team->id));
        Log::info('Company team handed to a new owner: InfoDot no longer lists the previous owner as a member.', ['team_id' => $team->id, 'from' => $leaver->id, 'to' => $successor->id]);

        return true;
    }
}
