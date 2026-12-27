<?php

namespace App\Actions\Ecosystem;

use App\Http\Middleware\EnsureCompanyEntitled;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Support\Connect;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps a person's companies here in step with InfoDot while they work, not only when they sign in (R-81).
 *
 * The central sign-in says who the person is and nothing about their companies. This reads the rest from InfoDot (the
 * package keeps the answer for a minute) and, when the answer differs from the one applied last:
 * - joins the person to the companies InfoDot lists, with InfoDot's role and name, through the same sync the older
 *   sign-in uses (an owner or administrator creates the company's team here; a member joins one that exists). Each
 *   company joined and each role changed is written to the HR audit log;
 * - for a company they hold here that InfoDot no longer lists, asks InfoDot's membership question through
 *   RecheckCompanyMembership, so leaving always happens one way and never on this answer alone: the company closes to
 *   them at the first "not a member", they leave the team once a second answer a minute later confirms it, the
 *   removal is announced as any other (TeamMemberRemoved) and written to the HR audit log, and a team they own passes
 *   to a confirmed successor or stays as it is.
 *
 * An ordinary page load costs one cache read: the sync runs only when the answer changed. While a company InfoDot no
 * longer lists is still held here (the membership question is not yet confirmed, or gave no clear answer), the answer
 * is applied again after a minute instead of being kept for the day.
 *
 * The business InfoDot says is active becomes the current team at sign-in only. During a session the person stays
 * where they are unless that company closes to them.
 */
class FollowInfoDotContext
{
    /** Connect is off, the account is not linked to InfoDot, or InfoDot does not know the person: nothing was read or changed. */
    public const SKIPPED = 'skipped';

    public const UNCHANGED = 'unchanged';

    public const APPLIED = 'applied';

    /** InfoDot says the person is suspended or unverified: the caller ends the session. */
    public const ENDED = 'ended';

    /** How long an applied answer is remembered, and how soon one that left something unsettled is applied again. */
    private const SETTLED_SECONDS = 86400;

    private const UNSETTLED_SECONDS = 60;

    public function __construct(private PersonContext $context, private SyncTeamsFromInfoDot $sync, private RecheckCompanyMembership $recheck) {}

    /**
     * @throws ConnectUnavailable when InfoDot cannot be reached and no answer under fifteen minutes old is held
     */
    public function __invoke(User $user, bool $atSignIn = false): string
    {
        $uuid = (string) $user->infodot_user_uuid;

        if (! Connect::enabled() || $uuid === '') {
            return self::SKIPPED;
        }

        $context = $this->context->for($uuid);

        if ($context === null) {
            return self::SKIPPED;
        }

        if (($context['person']['status'] ?? null) !== 'active') {
            return self::ENDED;
        }

        $identity = self::identity($context);
        $fingerprint = hash('sha256', (string) json_encode($identity));
        $key = 'dotconnect:applied:'.$user->getKey();

        if (! $atSignIn && Cache::get($key) === $fingerprint) {
            return self::UNCHANGED;
        }

        ($this->sync)($user, $identity, followActive: $atSignIn, revoke: false, record: true);

        $listed = array_column($identity['teams'], 'uuid');

        foreach ($this->unlisted($user, $listed) as $team) {
            ($this->recheck)($user, $team);
        }

        // What InfoDot says about the personal workspace is kept for the session, as the older sign-in keeps it.
        if (request()->hasSession()) {
            $personal = self::personalAnswer($identity);

            if ($personal === null) {
                request()->session()->forget(EnsureCompanyEntitled::PERSONAL_ANSWER);
            } else {
                request()->session()->put(EnsureCompanyEntitled::PERSONAL_ANSWER, $personal);
            }
        }

        Cache::put($key, $fingerprint, $this->unlisted($user, $listed, heldByOthers: true) === [] ? self::SETTLED_SECONDS : self::UNSETTLED_SECONDS);

        return self::APPLIED;
    }

    /**
     * The companies the person holds here that InfoDot's answer does not list.
     *
     * @param  list<string>  $listed
     * @param  bool  $heldByOthers  leave out the companies the person owns here: an owner is never simply detached
     * @return list<Team>
     */
    private function unlisted(User $user, array $listed, bool $heldByOthers = false): array
    {
        $user->unsetRelation('teams')->unsetRelation('ownedTeams');

        return $user->allTeams()
            ->filter(fn (Team $team) => $team->isInfoDotCompany() && ! in_array($team->infodot_team_uuid, $listed, true))
            ->reject(fn (Team $team) => $heldByOthers && $team->user_id === $user->id)
            ->values()
            ->all();
    }

    /**
     * InfoDot's answer about the person's personal workspace: true only when it may use Dot.HR, null when the answer
     * lists no personal workspace.
     *
     * @param  array{teams: list<array<string, mixed>>, current_team_uuid: ?string}  $identity
     */
    private static function personalAnswer(array $identity): ?bool
    {
        foreach ($identity['teams'] as $team) {
            if ($team['personal'] === true) {
                return $team['entitled'] === true;
            }
        }

        return null;
    }

    /**
     * The context in the shape the sign-in sync already reads: one entry per company with the role older platforms
     * understand and whether the company may use Dot.HR.
     *
     * @param  array<string, mixed>  $context
     * @return array{teams: list<array<string, mixed>>, current_team_uuid: ?string}
     */
    private static function identity(array $context): array
    {
        $teams = [];

        foreach ((array) ($context['companies'] ?? []) as $company) {
            if (! is_array($company) || blank($company['uuid'] ?? null)) {
                continue;
            }

            $teams[] = [
                'uuid' => (string) $company['uuid'],
                'name' => (string) ($company['name'] ?? ''),
                'personal' => (bool) ($company['personal'] ?? false),
                'role' => (string) ($company['role'] ?? ''),
                'infodot_role' => is_string($company['infodot_role'] ?? null) ? $company['infodot_role'] : null,
                'entitled' => ($company['access']['allowed'] ?? false) === true,
                'access' => is_string($company['access']['reason'] ?? null) ? $company['access']['reason'] : null,
            ];
        }

        $active = $context['active_company_uuid'] ?? null;

        return ['teams' => $teams, 'current_team_uuid' => is_string($active) && $active !== '' ? $active : null];
    }
}
