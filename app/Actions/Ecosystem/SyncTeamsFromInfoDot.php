<?php

namespace App\Actions\Ecosystem;

use App\Models\Team;
use App\Models\User;
use App\Services\Hr\Audit;
use App\Support\TakeTurns;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Jetstream\Jetstream;

/**
 * Applies the companies InfoDot says a person belongs to, on every sign-in.
 *
 * A company here is a team linked to an InfoDot team by uuid. Rules:
 * - Only people InfoDot lists as owner or admin of a company create its team here;
 *   an ordinary member is attached once it exists, so a member can never become
 *   the local owner of someone else's company.
 * - Membership and role follow InfoDot (owner and admin become admin, editor stays
 *   editor, anything else the least powerful role this app has).
 * - Companies InfoDot no longer lists for the person are detached, so removing
 *   someone in InfoDot removes their access here at their next sign-in.
 * - The company InfoDot says is active becomes the person's current team.
 * - Personal teams are never linked or removed.
 * - R-50: a company InfoDot marks `entitled: false` for this platform is not created or updated here and cannot
 *   become the current team. The person's membership of it is left exactly as it was (nothing is removed when
 *   access ends). A response without the `entitled` key (an older InfoDot) is handled as before.
 */
class SyncTeamsFromInfoDot
{
    /**
     * @param  array<string, mixed>  $identity  the redeem response
     * @param  bool  $followActive  what belongs to a sign-in: the company InfoDot says is active becomes the current
     *                              team, and a person on a refused company is moved off it (R-81: false when the same
     *                              rules are applied during a session, where the person stays where they are working)
     * @param  bool  $revoke  detach the person from companies InfoDot no longer lists (R-81: false when the caller
     *                        confirms each of those with InfoDot's membership question, see RecheckCompanyMembership)
     * @param  bool  $record  write each company joined and each role changed to the HR audit log, as the membership
     *                        re-check does for the changes it makes (R-81: true when Connect applies InfoDot's answer)
     */
    public function __invoke(User $user, array $identity, bool $followActive = true, bool $revoke = true, bool $record = false): void
    {
        $listed = collect($identity['teams'] ?? [])
            ->filter(fn ($t) => is_array($t) && filled($t['uuid'] ?? null) && ! ($t['personal'] ?? false))
            ->keyBy('uuid');

        $admitted = $listed->filter(fn ($t) => self::admits($t));
        $refused = $listed->keys()->diff($admitted->keys())->map(fn ($uuid) => (string) $uuid)->all();

        TakeTurns::on($user, function () use ($user, $listed, $admitted, $refused, $identity, $followActive, $revoke, $record) {
            $this->holdTheirCompanies($user, $listed->keys()->all());

            foreach ($admitted as $uuid => $info) {
                $this->apply($user, (string) $uuid, $info, $record);
                $this->forgetCachedTeams($user);
            }

            // Still listed, entitled or not: a company without the platform keeps its members here.
            if ($revoke) {
                $this->revoke($user, $listed->keys()->map(fn ($uuid) => (string) $uuid)->all());
            }
            $this->forgetCachedTeams($user);

            if (! $followActive) {
                return;
            }

            $active = $identity['current_team_uuid'] ?? null;
            $team = $active && $admitted->has($active) ? Team::where('infodot_team_uuid', $active)->first() : null;

            if ($team && $user->belongsToTeam($team)) {
                $user->switchTeam($team);
            }

            $this->leaveRefusedCompany($user, $admitted->keys()->map(fn ($uuid) => (string) $uuid)->all(), $refused);
        }, $user);
    }

    /**
     * Colleagues can sign in at the same moment. Who owns a company and who can take it over is decided by one of them at a time, or a company
     * could be handed to someone who is just leaving it.
     *
     * @param  list<int|string>  $named
     */
    private function holdTheirCompanies(User $user, array $named): void
    {
        $this->forgetCachedTeams($user);
        DB::table('teams')->whereIn('id', $user->allTeams()->pluck('id')->all())->orWhereIn('infodot_team_uuid', array_map('strval', $named))
            ->orderBy('id')->lockForUpdate()->pluck('id');
        $this->forgetCachedTeams($user);
    }

    /**
     * Whether InfoDot admits this company to the platform: `entitled` exactly true, or no such key at all (an
     * InfoDot from before R-50, where absence is not a refusal).
     *
     * @param  array<string, mixed>  $team
     */
    public static function admits(array $team): bool
    {
        return ! array_key_exists('entitled', $team) || $team['entitled'] === true;
    }

    /**
     * A company without the platform cannot stay the person's current one: move to a company that has it, else
     * to their personal workspace, else to none.
     *
     * @param  list<string>  $admitted
     * @param  list<string>  $refused
     */
    private function leaveRefusedCompany(User $user, array $admitted, array $refused): void
    {
        $current = $user->current_team_id ? Team::find($user->current_team_id) : null;

        if (! $current || ! in_array((string) $current->infodot_team_uuid, $refused, true)) {
            return;
        }

        $next = $user->allTeams()->first(fn ($team) => in_array((string) $team->infodot_team_uuid, $admitted, true)) ?? $user->personalTeam();

        if ($next) {
            $user->switchTeam($next);
        } else {
            $user->forceFill(['current_team_id' => null])->save();
        }

        $this->forgetCachedTeams($user);
    }

    /** Membership checks read relations cached on the model; reload after changing them. */
    private function forgetCachedTeams(User $user): void
    {
        $user->unsetRelation('teams')->unsetRelation('ownedTeams')->unsetRelation('currentTeam');
    }

    /**
     * @param  array<string, mixed>  $info
     */
    private function apply(User $user, string $uuid, array $info, bool $record = false): void
    {
        $role = (string) ($info['role'] ?? '');
        $team = Team::where('infodot_team_uuid', $uuid)->first();

        if (! $team) {
            if (! in_array($role, ['owner', 'admin'], true)) {
                return;
            }

            try {
                $team = DB::transaction(fn () => Team::forceCreate([
                    'user_id' => $user->id,
                    'name' => (string) ($info['name'] ?? 'Company'),
                    'personal_team' => false,
                    'infodot_team_uuid' => $uuid,
                ]));
            } catch (UniqueConstraintViolationException) {
                // A colleague signed in at the same moment and opened it: this person joins it.
                $team = Team::where('infodot_team_uuid', $uuid)->lockForUpdate()->firstOrFail();
            }

            if ($record && $team->wasRecentlyCreated) {
                Audit::asSystem(fn () => Audit::record('membership.company_opened_from_infodot', $user, [], [], $team->id));
            }
        } elseif (filled($info['name'] ?? null) && $team->name !== $info['name']) {
            $team->forceFill(['name' => $info['name']])->save();
        }

        if ($team->user_id === $user->id) {
            return; // the local owner needs no membership row
        }

        $localRole = self::localRole($role, is_string($info['infodot_role'] ?? null) ? $info['infodot_role'] : null);

        if ($user->belongsToTeam($team)) {
            $current = $record ? DB::table('team_user')->where('team_id', $team->id)->where('user_id', $user->id)->value('role') : null;
            $team->users()->updateExistingPivot($user->id, ['role' => $localRole]);

            if ($record && $current !== $localRole) {
                Audit::asSystem(fn () => Audit::record('membership.role_synced', $user, [], ['role' => ['from' => $current, 'to' => $localRole]], $team->id));
            }
        } else {
            $team->users()->attach($user->id, ['role' => $localRole]);

            if ($record) {
                Audit::asSystem(fn () => Audit::record('membership.joined_from_infodot', $user, [], ['role' => ['from' => null, 'to' => $localRole]], $team->id));
            }
        }
    }

    /**
     * @param  list<string>  $keep
     */
    private function revoke(User $user, array $keep): void
    {
        $stale = $user->allTeams()->filter(fn ($team) => filled($team->infodot_team_uuid) && ! in_array($team->infodot_team_uuid, $keep, true));

        foreach ($stale as $team) {
            if ($team->user_id === $user->id) {
                // Cannot detach a team's owner; surface it instead of leaving it silent.
                Log::warning('InfoDot no longer lists a company this person owns locally.', ['team_id' => $team->id, 'user_id' => $user->id]);

                continue;
            }

            $team->users()->detach($user->id);

            if ($user->current_team_id === $team->id) {
                $user->forceFill(['current_team_id' => null])->save();
            }
        }
    }

    /**
     * InfoDot's company role as this app's team role (owner and admin are admin here).
     *
     * InfoDot sends two words: `role`, which older platforms understand and which says "editor" for a manager and a member alike, and
     * `infodot_role`, the exact one. The exact one decides when it is there: a manager is a manager here, a member sees only their own
     * record. It can lower what `role` says, never raise it. Without it, `role` decides as before.
     */
    public static function localRole(string $role, ?string $infodotRole = null): string
    {
        $wanted = match (true) {
            in_array($role, ['owner', 'admin'], true) => 'admin',
            $role === 'editor' => in_array($infodotRole, [null, '', 'manager'], true) ? 'editor' : 'viewer',
            default => 'viewer',
        };

        return Jetstream::findRole($wanted) ? $wanted : 'editor';
    }
}
