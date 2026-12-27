<?php

namespace Tests\Feature;

use App\Http\Middleware\CaptureAuditContext;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\FollowBusinessContext;
use App\Listeners\ApplyConnectEvent;
use App\Models\HrAuditLog;
use App\Models\Team;
use App\Models\User;
use App\Sso\HrProvisioner;
use Dot\Connect\Events\ConnectEventReceived;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Jetstream\Events\TeamMemberRemoved;
use Tests\TestCase;

/**
 * R-81: with Dot Connect on, a person's companies, roles and access in Dot.HR follow InfoDot at sign-in and while they
 * work, and InfoDot's changes arrive as events that make this app ask InfoDot again. Leaving a company still goes
 * through the membership re-check (RecheckCompanyMembership: closed at the first "not a member", removed and recorded
 * once a second answer confirms it). Dot.HR fails closed: when InfoDot cannot be asked and its last answer is more
 * than fifteen minutes old, a company's records stay closed, while the ways out, the person's own account and their
 * personal workspace stay open. With Connect off (the default) nothing is read and nothing changes.
 */
class ConnectBusinessContextTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANIES = 'https://infodot.test/api/ecosystem/companies/';

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private const GLOBEX = '22222222-2222-4222-8222-222222222222';

    private FakeHub $hub;

    private User $user;

    /**
     * What InfoDot's membership question answers for a company, when it should differ from what InfoDot says about
     * the person: a role, null (not a member) or false (no clear answer).
     *
     * @var array<string, array<string, string>|null|false>
     */
    private array $membership = [];

    private int $membershipAsked = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'hr.entitlement_check' => true,
            'ecosystem.infodot.platform' => 'hr',
            'ecosystem.infodot.secret' => Str::random(40),
            'ecosystem.infodot.redeem_url' => 'https://infodot.test/api/ecosystem/redeem',
            'ecosystem.infodot.companies_url' => null,
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'hr',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => Str::random(40),
        ]);

        $this->hub = (new FakeHub)->install();

        // InfoDot's older company read: whether the company holds Dot.HR and, asked with member=, whether the person is
        // still in the company and in what role.
        Http::fake([self::COMPANIES.'*' => function (Request $request) {
            preg_match('#/companies/([^/]+)/platforms#', $request->url(), $m);
            $company = rawurldecode($m[1] ?? '');
            $asksAboutThePerson = str_contains($request->url(), 'member=');
            $this->membershipAsked += $asksAboutThePerson ? 1 : 0;

            if ($this->hub->down) {
                return Http::response('', 503);
            }

            $body = ['contract' => 2, 'platform' => 'hr', 'company' => ['uuid' => $company, 'personal' => false], 'platforms' => [['key' => 'hr', 'entitled' => true, 'available' => true]]];
            $answer = array_key_exists($company, $this->membership) ? $this->membership[$company] : $this->listedRole($company);

            if ($asksAboutThePerson && $answer !== false) {
                $body['member'] = $answer;
            }

            return Http::response($body);
        }]);

        $this->user = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
    }

    // ---- helpers ---------------------------------------------------------------------------------

    /**
     * One company in InfoDot's answer about a person.
     *
     * @return array<string, mixed>
     */
    private function company(string $uuid, string $name, string $role, bool $allowed = true, bool $personal = false): array
    {
        return [
            'uuid' => $uuid, 'name' => $name, 'personal' => $personal, 'role' => $role, 'infodot_role' => $role === 'editor' ? 'manager' : $role,
            'access' => ['allowed' => $allowed, 'reason' => $allowed ? null : 'not_activated'],
        ];
    }

    /**
     * What InfoDot says about the person from now on.
     *
     * @param  list<array<string, mixed>>  $companies
     */
    private function infodotSays(array $companies, ?string $active = null, string $status = 'active'): void
    {
        $this->hub->people[self::PERSON] = [
            'contract' => 1,
            'platform' => 'hr',
            'person' => ['uuid' => self::PERSON, 'status' => $status, 'name' => 'Ada'],
            'active_company_uuid' => $active,
            'companies' => $status === 'active' ? $companies : [],
        ];
    }

    /**
     * The membership answer that agrees with what InfoDot says about the person.
     *
     * @return array<string, string>|null
     */
    private function listedRole(string $company): ?array
    {
        foreach ($this->hub->people[self::PERSON]['companies'] ?? [] as $listed) {
            if ($listed['uuid'] === $company) {
                return ['role' => $listed['role']];
            }
        }

        return null;
    }

    private function open(): TestResponse
    {
        return $this->actingAs($this->user->fresh())->get(route('dashboard'));
    }

    /** A company that already exists here, owned by someone else, with the person in it. */
    private function memberOf(string $uuid, string $name, string $role = 'editor'): Team
    {
        $team = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => $name, 'personal_team' => false, 'infodot_team_uuid' => $uuid]);
        $team->users()->attach($this->user->id, ['role' => $role]);

        return $team;
    }

    private function role(Team $team): ?string
    {
        return $team->users()->where('users.id', $this->user->id)->first()?->membership->role;
    }

    /** How many times an action was written to the HR audit log for a company, with no actor (InfoDot's change, not a person's). */
    private function recorded(string $action, Team $team): int
    {
        return HrAuditLog::withoutTeamScope(fn () => HrAuditLog::query()->where('team_id', $team->id)->where('action', $action)
            ->whereNull('actor_user_id')->where('subject_id', $this->user->id)->count());
    }

    /** @param  array<string, mixed>  $data */
    private function deliver(string $type, ?string $company, ?string $person, array $data = [], ?string $id = null): TestResponse
    {
        return $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'hr']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', [
                'id' => $id ?? (string) Str::uuid(), 'type' => $type, 'version' => 1, 'sequence' => (int) (microtime(true) * 1_000_000),
                'company_uuid' => $company, 'person_uuid' => $person, 'occurred_at' => now()->toIso8601String(), 'data' => $data,
            ]);
    }

    // ---- off by default --------------------------------------------------------------------------

    public function test_with_connect_off_infodot_is_never_asked_and_events_are_not_received(): void
    {
        config(['dotconnect.enabled' => false]);
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $this->open()->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
        $this->assertSame(0, $this->membershipAsked);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->deliver('member.removed', self::ACME, self::PERSON)->assertNotFound();
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertSame(0, HrAuditLog::withoutTeamScope(fn () => HrAuditLog::query()->where('action', 'like', 'membership.%')->count()));
    }

    public function test_with_connect_off_the_central_sign_in_reads_no_context_and_joins_no_company(): void
    {
        config(['dotconnect.enabled' => false]);
        Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')], self::ACME);

        app(HrProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertSame(0, $this->hub->hits['context']);
        $this->assertSame(0, $this->user->fresh()->teams()->count());
    }

    public function test_with_connect_off_an_infodot_outage_closes_nothing(): void
    {
        config(['dotconnect.enabled' => false]);
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->hub->down = true;

        $this->open()->assertOk();
        $this->travel(20)->minutes();
        $this->open()->assertOk();

        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
    }

    public function test_an_account_not_linked_to_infodot_is_left_alone(): void
    {
        $local = User::factory()->withPersonalTeam()->create();

        $this->actingAs($local)->get(route('dashboard'))->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_the_context_is_followed_after_the_audit_context_and_before_the_company_check(): void
    {
        $web = app('router')->getMiddlewareGroups()['web'];

        $this->assertContains(FollowBusinessContext::class, $web);
        $this->assertLessThan(array_search(FollowBusinessContext::class, $web, true), array_search(CaptureAuditContext::class, $web, true));
        $this->assertLessThan(array_search(EnsureCompanyEntitled::class, $web, true), array_search(FollowBusinessContext::class, $web, true));
    }

    public function test_a_guest_is_left_alone(): void
    {
        $this->get('/')->assertOk();
        $this->get(route('login'))->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    public function test_a_person_infodot_does_not_know_is_left_alone(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->open()->assertOk();

        $this->assertSame(1, $this->hub->hits['context']);
        $this->assertSame(0, $this->membershipAsked);
        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }

    // ---- following InfoDot during a session ------------------------------------------------------

    public function test_a_company_the_person_owns_in_infodot_appears_here_without_a_new_sign_in(): void
    {
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner')], self::ACME);

        $this->open()->assertOk();

        $team = Team::where('infodot_team_uuid', self::ACME)->first();
        $this->assertNotNull($team);
        $this->assertSame($this->user->id, $team->user_id);
        $this->assertSame(1, $this->recorded('membership.company_opened_from_infodot', $team));
        // During a session the person stays in the workspace they are working in.
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);
    }

    public function test_someone_added_to_an_existing_company_joins_it_with_the_role_infodot_gives_and_it_is_recorded(): void
    {
        $team = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')]);

        $this->open()->assertOk();

        $this->assertSame('admin', $this->role($team));
        $this->assertSame(1, $this->recorded('membership.joined_from_infodot', $team));
    }

    public function test_an_ordinary_member_never_creates_someone_elses_company(): void
    {
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
    }

    public function test_a_company_that_may_not_use_hr_is_not_created_and_keeps_its_members_where_they_are(): void
    {
        $globex = $this->memberOf(self::GLOBEX, 'Globex');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'owner', allowed: false), $this->company(self::GLOBEX, 'Globex', 'viewer', allowed: false)]);

        $this->open()->assertOk();

        $this->assertSame(0, Team::where('infodot_team_uuid', self::ACME)->count());
        $this->assertSame('editor', $this->role($globex));
        $this->assertSame(0, $this->membershipAsked);
    }

    public function test_someone_removed_in_infodot_is_shut_out_at_once_and_leaves_once_infodot_confirms_it_and_it_is_recorded(): void
    {
        Event::fake([TeamMemberRemoved::class]);
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);

        // InfoDot stops listing them: the company closes to them on their next page, which does not run as another workspace.
        $this->infodotSays([]);
        $this->travel(61)->seconds();
        $this->open()->assertRedirect(route('dashboard'))->assertSessionHas('flash.bannerStyle', 'danger');

        $person = $this->user->fresh();
        $this->assertTrue($person->currentTeam->personal_team);
        $this->assertTrue($person->belongsToTeam($team), 'one answer shuts them out; it does not remove them');
        $this->assertSame(0, $this->recorded('membership.revoked_by_infodot', $team));

        // A second answer, a minute later, confirms it: they leave as any removed member does, and it is recorded once.
        $this->travel(61)->seconds();
        $this->open()->assertOk();
        $this->open()->assertOk();

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        $this->assertSame(1, $this->recorded('membership.revoked_by_infodot', $team));
        Event::assertDispatchedTimes(TeamMemberRemoved::class, 1);
    }

    public function test_a_request_that_changes_something_stops_when_the_company_it_was_made_in_has_just_closed(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme', 'admin');
        $this->user->switchTeam($team);
        $this->infodotSays([]);

        $this->actingAs($this->user->fresh())->postJson(route('positions.store'), ['title' => 'Kiln operator'])
            ->assertForbidden()->assertJson(['reason' => 'not_a_member']);

        $this->assertDatabaseMissing('positions', ['title' => 'Kiln operator']);
    }

    public function test_a_company_infodot_no_longer_lists_is_left_only_when_the_membership_question_confirms_it(): void
    {
        $acme = $this->memberOf(self::ACME, 'Acme');
        $this->membership[self::ACME] = false; // no clear answer
        $this->infodotSays([]);

        $this->open()->assertOk();
        $this->travel(61)->seconds();
        $this->open()->assertOk();
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $this->assertTrue($this->user->fresh()->belongsToTeam($acme), 'an unclear answer changes nothing');
        $this->assertGreaterThanOrEqual(3, $this->membershipAsked, 'the unsettled company is asked about again each minute, not left for the day');

        // And when the membership question says they are still a member, they stay, whatever the context said.
        $this->membership[self::ACME] = ['role' => 'editor'];
        $this->travel(61)->seconds();
        $this->open()->assertOk();
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $this->assertTrue($this->user->fresh()->belongsToTeam($acme));
        $this->assertSame(0, $this->recorded('membership.revoked_by_infodot', $acme));
    }

    public function test_a_company_the_person_owns_here_is_never_simply_detached(): void
    {
        $team = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([]);

        $this->open()->assertOk();
        $this->travel(61)->seconds();
        $this->open()->assertOk();
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        // Nobody InfoDot confirms as owner or administrator is there to take it, so it stays theirs and nothing is deleted.
        $this->assertSame($this->user->id, $team->fresh()->user_id);
        $this->assertTrue($this->user->fresh()->ownsTeam($team->fresh()));
        $this->assertSame(1, $this->membershipAsked, 'an owned company does not keep the answer unsettled');
    }

    public function test_a_role_changed_in_infodot_is_followed_and_recorded_and_an_unknown_role_only_reads(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme', 'admin');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'something_new')]);

        $this->open()->assertOk();

        $this->assertSame('viewer', $this->role($team));
        $this->assertSame(1, $this->recorded('membership.role_synced', $team));
    }

    public function test_a_renamed_company_is_renamed_here(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme Holdings', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_infodot_is_asked_once_a_minute_and_an_unchanged_answer_is_not_applied_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();
        $this->open()->assertOk();
        $this->assertSame(1, $this->hub->hits['context']);

        // A change made here by hand survives an unchanged answer: the sync did not run again.
        $team->users()->updateExistingPivot($this->user->id, ['role' => 'admin']);
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $this->assertSame(2, $this->hub->hits['context']);
        $this->assertSame('admin', $this->role($team));
        $this->assertSame(0, $this->recorded('membership.role_synced', $team));
    }

    public function test_what_infodot_says_about_the_personal_workspace_is_kept_for_the_session(): void
    {
        $this->infodotSays([$this->company('99999999-9999-4999-8999-999999999999', 'Ada', 'owner', allowed: true, personal: true)]);

        $this->open()->assertOk()->assertSessionHas(EnsureCompanyEntitled::PERSONAL_ANSWER, true);
    }

    public function test_a_person_infodot_has_suspended_is_signed_out(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([], null, 'suspended');

        $this->open()->assertRedirect(route('login'));

        $this->assertGuest('web');
        $this->assertTrue($this->user->fresh()->belongsToTeam($team), 'suspension ends the session, it does not rewrite the company');
    }

    public function test_a_suspended_person_working_through_livewire_is_told_they_are_signed_out(): void
    {
        $this->infodotSays([], null, 'unverified');

        $this->actingAs($this->user->fresh())->withHeaders(['X-Livewire' => 'true'])->post('/livewire/update', [])->assertUnauthorized();

        $this->assertGuest('web');
    }

    // ---- InfoDot cannot be reached: Dot.HR fails closed ------------------------------------------

    public function test_when_infodot_is_down_the_last_answer_is_used_for_fifteen_minutes_then_the_company_is_held_closed(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();

        $this->hub->down = true;
        $this->travel(10)->minutes();
        $this->open()->assertOk();

        $this->travel(6)->minutes();
        $this->open()->assertStatus(503)
            ->assertHeader('Retry-After', '60')
            ->assertSee('Dot.HR cannot confirm your access right now')
            ->assertSee('Dot.HR cannot confirm your access to Acme right now')
            ->assertSee('Nothing has been deleted or changed.')
            ->assertSee('Your personal workspace')
            ->assertSee('Sign out')
            ->assertDontSee('DOTCONNECT')
            ->assertDontSee('Everything recorded here is kept as it is.');
        $this->actingAs($this->user->fresh())->getJson(route('employees.index'))->assertStatus(503)->assertJson(['reason' => 'access_unconfirmed']);
        $this->actingAs($this->user->fresh())->withHeaders(['X-Livewire' => 'true'])->post('/livewire/update', [])->assertStatus(503);

        // Nothing was deleted or changed, and nobody was signed out.
        $person = $this->user->fresh();
        $this->assertAuthenticatedAs($person, 'web');
        $this->assertTrue($person->belongsToTeam($team));
        $this->assertSame($team->id, $person->current_team_id);
        $this->assertSame('editor', $this->role($team));
        $this->assertSame(0, HrAuditLog::withoutTeamScope(fn () => HrAuditLog::query()->where('action', 'like', 'membership.%')->count()));
    }

    public function test_while_a_company_is_held_closed_the_ways_out_the_persons_own_account_and_their_personal_workspace_stay_open(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->hub->down = true;
        $this->open()->assertStatus(503);

        // Public pages and the person's own account.
        $this->actingAs($this->user->fresh())->get('/')->assertSuccessful();
        $this->actingAs($this->user->fresh())->get(route('profile.show'))->assertOk();

        // Switching to the personal workspace works, and that workspace is open.
        $personal = $this->user->personalTeam();
        $this->actingAs($this->user->fresh())->put(route('current-team.update'), ['team_id' => $personal->id])->assertRedirect();
        $this->assertSame($personal->id, $this->user->fresh()->current_team_id);
        $this->open()->assertOk();

        // Back in the company it is still closed; signing out always works.
        $this->actingAs($this->user->fresh())->put(route('current-team.update'), ['team_id' => $team->id])->assertRedirect();
        $this->open()->assertStatus(503);
        $this->actingAs($this->user->fresh())->post(route('logout'))->assertRedirect();
        $this->assertGuest('web');
    }

    public function test_a_team_infodot_does_not_know_is_not_held_closed(): void
    {
        $local = Team::forceCreate(['user_id' => $this->user->id, 'name' => 'Local only', 'personal_team' => false]);
        $this->user->switchTeam($local);
        $this->hub->down = true;

        $this->open()->assertOk();
    }

    public function test_infodot_coming_back_opens_the_company_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->hub->down = true;
        $this->open()->assertStatus(503);

        $this->hub->down = false;
        $this->travel(61)->seconds();
        $this->open()->assertOk();

        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
    }

    public function test_a_missing_secret_on_this_server_locks_nobody_out(): void
    {
        config(['dotconnect.secret' => null]);
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->open()->assertOk();

        $this->assertSame(0, $this->hub->hits['context']);
    }

    // ---- central sign-in -------------------------------------------------------------------------

    public function test_at_sign_in_the_person_joins_the_companies_infodot_lists_and_opens_in_the_business_they_are_working_in(): void
    {
        $acme = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor'), $this->company(self::GLOBEX, 'Globex', 'owner')], self::GLOBEX);

        app(HrProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $person = $this->user->fresh();
        $globex = Team::where('infodot_team_uuid', self::GLOBEX)->firstOrFail();
        $this->assertSame('editor', $this->role($acme));
        $this->assertSame($person->id, $globex->user_id);
        $this->assertSame($globex->id, $person->current_team_id);
        $this->assertSame(1, $this->recorded('membership.joined_from_infodot', $acme));
    }

    public function test_sign_in_still_completes_when_infodot_cannot_be_asked(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->hub->down = true;

        app(HrProvisioner::class)->afterSignIn($this->user, ['sub' => self::PERSON]);

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertTrue($this->user->fresh()->currentTeam->personal_team);
    }

    // ---- events from InfoDot ---------------------------------------------------------------------

    public function test_an_event_is_applied_once(): void
    {
        $listeners = Event::getRawListeners()[ConnectEventReceived::class] ?? [];

        $this->assertSame([ApplyConnectEvent::class.'@handle'], $listeners);
    }

    public function test_a_removal_event_asks_infodot_now_closes_the_company_at_once_and_the_person_leaves_once_confirmed(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->open()->assertOk();

        $this->infodotSays([]);
        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk()->assertExactJson(['status' => 'accepted']);

        $person = $this->user->fresh();
        $this->assertTrue($person->currentTeam->personal_team, 'closed to them at once, without waiting for the minute an answer is kept');
        $this->assertTrue($person->belongsToTeam($team));

        $this->travel(61)->seconds();
        $this->flushHeaders()->open()->assertOk();

        $this->assertFalse($this->user->fresh()->belongsToTeam($team));
        $this->assertSame(1, $this->recorded('membership.revoked_by_infodot', $team));
    }

    public function test_a_removal_event_infodot_does_not_bear_out_removes_nobody(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->user->switchTeam($team);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);

        $this->deliver('member.removed', self::ACME, self::PERSON)->assertOk();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertSame($team->id, $this->user->fresh()->current_team_id);
    }

    public function test_an_added_or_role_change_event_is_followed_at_once(): void
    {
        $team = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);

        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $this->deliver('member.added', self::ACME, self::PERSON, ['role' => 'editor'])->assertOk();
        $this->assertSame('editor', $this->role($team));

        $this->infodotSays([$this->company(self::ACME, 'Acme', 'admin')]);
        $this->deliver('member.role_changed', self::ACME, self::PERSON, ['role' => 'admin'])->assertOk();
        $this->assertSame('admin', $this->role($team));
    }

    public function test_an_event_delivered_twice_is_applied_once(): void
    {
        $team = Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::ACME]);
        $this->infodotSays([$this->company(self::ACME, 'Acme', 'editor')]);
        $id = (string) Str::uuid();

        $this->deliver('member.added', self::ACME, self::PERSON, ['role' => 'editor'], $id)->assertOk()->assertExactJson(['status' => 'accepted']);
        $asked = $this->hub->hits['context'];
        $this->deliver('member.added', self::ACME, self::PERSON, ['role' => 'editor'], $id)->assertOk()->assertExactJson(['status' => 'duplicate']);

        $this->assertSame($asked, $this->hub->hits['context'], 'the repeat is acknowledged without asking InfoDot again');
        $this->assertSame('editor', $this->role($team));
        $this->assertSame(1, $this->recorded('membership.joined_from_infodot', $team));
        $this->assertSame(1, $team->users()->where('users.id', $this->user->id)->count());
    }

    public function test_an_event_that_cannot_be_checked_with_infodot_is_refused_so_it_is_sent_again(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $jwt = $this->hub->pass(['aud' => 'hr']);
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'company.updated', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::GLOBEX, 'occurred_at' => now()->toIso8601String()])
            ->assertOk(); // the signing key is now held

        $this->hub->down = true;
        $id = (string) Str::uuid();
        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$jwt, 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => $id, 'type' => 'member.removed', 'version' => 1, 'sequence' => 2, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertStatus(500);

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
        $this->assertDatabaseMissing('dotconnect_events', ['event_id' => $id]);
    }

    public function test_a_renamed_company_arrives_as_an_event(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->deliver('company.updated', self::ACME, null, ['name' => 'Acme Holdings', 'changed' => ['name']])->assertOk();

        $this->assertSame('Acme Holdings', $team->fresh()->name);
    }

    public function test_an_event_about_a_company_or_person_unknown_here_is_accepted_and_changes_nothing(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');

        $this->deliver('member.removed', self::ACME, 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb')->assertOk();
        $this->deliver('company.updated', self::GLOBEX, null, ['name' => 'Globex'])->assertOk();
        $this->deliver('company.closed', self::ACME, null)->assertOk();

        $this->assertSame('editor', $this->role($team));
        $this->assertSame(self::ACME, $team->fresh()->infodot_team_uuid);
        $this->assertSame(0, Team::where('infodot_team_uuid', self::GLOBEX)->count());
    }

    public function test_only_infodot_may_deliver_events(): void
    {
        $team = $this->memberOf(self::ACME, 'Acme');
        $this->infodotSays([]);

        $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$this->hub->pass(['aud' => 'hr', 'azp' => 'files']), 'Accept' => 'application/json'])
            ->postJson('/api/connect/v1/events', ['id' => (string) Str::uuid(), 'type' => 'member.removed', 'version' => 1, 'sequence' => 1, 'company_uuid' => self::ACME, 'person_uuid' => self::PERSON, 'occurred_at' => now()->toIso8601String()])
            ->assertForbidden();
        $this->flushHeaders()->postJson('/api/connect/v1/events', [])->assertUnauthorized();

        $this->assertTrue($this->user->fresh()->belongsToTeam($team));
    }
}
