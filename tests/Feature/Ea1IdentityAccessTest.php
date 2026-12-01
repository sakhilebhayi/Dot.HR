<?php

namespace Tests\Feature;

use App\Models\HrAuditLog;
use App\Models\HrGrant;
use App\Models\ProfessionalProfile;
use App\Models\Team;
use App\Models\User;
use App\Models\Vacancy;
use App\Sso\HrProvisioner;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsHrTeams;
use Tests\TestCase;

/**
 * EA-1 (enterprise readiness audit, identity and access): regression tests for S-01, S-02, S-04, T-01, T-02, T-03 and T-04.
 * The exploit detail behind S-01 is kept out of the public repository; these tests pin the fixed behaviour.
 */
class Ea1IdentityAccessTest extends TestCase
{
    use BuildsHrTeams;
    use RefreshDatabase;

    private const COMPANY = '33333333-3333-4333-8333-333333333333';

    /** @var array<string, array<string, mixed>|null> person uuid => InfoDot's `member` answer (null = not a member) */
    private array $members = [];

    private bool $infodotKnowsMembership = true;

    protected function setUp(): void
    {
        parent::setUp();

        config(['ecosystem.infodot' => [
            'redeem_url' => 'https://infodot.test/api/ecosystem/redeem',
            'platform' => 'hr',
            'secret' => 'service-secret-for-tests',
            'timeout' => 2,
            'provision' => true,
        ]]);

        Http::fake(['https://infodot.test/api/ecosystem/companies/*' => function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $body = ['company' => ['uuid' => self::COMPANY], 'platform' => ['key' => 'hr', 'entitled' => true]];

            if (isset($query['member']) && $this->infodotKnowsMembership) {
                $body['member'] = $this->members[$query['member']] ?? null;
            }

            return Http::response($body);
        }]);
    }

    /** A company team linked to InfoDot, owned by $owner, with $owner working in it. */
    private function company(User $owner): Team
    {
        $team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Acme Ltd', 'personal_team' => false, 'infodot_team_uuid' => self::COMPANY]);
        $owner->forceFill(['infodot_user_uuid' => 'owner-uuid'])->save();
        $owner->switchTeam($team);
        $this->members['owner-uuid'] = ['role' => 'owner'];

        return $team;
    }

    private function joined(Team $team, string $role, string $uuid): User
    {
        $user = User::factory()->create(['infodot_user_uuid' => $uuid]);
        $team->users()->attach($user, ['role' => $role]);
        $user->forceFill(['current_team_id' => $team->id])->save();

        return $user->fresh();
    }

    // ── S-01 / S-02 ──────────────────────────────────────────────────────────

    public function test_changing_an_email_drops_its_verification_so_it_can_never_link_an_employee_record(): void
    {
        $owner = $this->owner();
        $member = $this->memberOf($owner, 'viewer');
        $record = $this->employeeIn($owner->currentTeam, null, ['email' => 'new.hire@example.test']);

        $this->actingAs($member)->put('/user/profile-information', ['name' => $member->name, 'email' => 'new.hire@example.test'])
            ->assertSessionHasNoErrors();

        $member->refresh();
        $this->assertSame('new.hire@example.test', $member->email);
        $this->assertNull($member->email_verified_at, 'an address nobody proved is not verified');

        event(new Login('web', $member, false));
        $this->assertNull($record->fresh()->user_id, 'the record stays unlinked');
        $this->actingAs($member)->get(route('my-work.data'))->assertNotFound();
    }

    public function test_an_infodot_linked_account_cannot_change_its_email_here(): void
    {
        $owner = $this->owner();
        $member = $this->memberOf($owner, 'viewer');
        $member->forceFill(['infodot_user_uuid' => 'member-uuid'])->save();
        $before = $member->email;

        $this->actingAs($member)->put('/user/profile-information', ['name' => 'New Name', 'email' => 'someone.else@example.test'])
            ->assertSessionHasErrorsIn('updateProfileInformation', 'email');

        $this->assertSame($before, $member->fresh()->email);
        $this->assertNotNull($member->fresh()->email_verified_at);
    }

    public function test_with_infodot_sign_in_enforced_nobody_changes_their_email_here(): void
    {
        config(['dotsso.enabled' => true]);
        $owner = $this->owner();

        $this->actingAs($owner)->put('/user/profile-information', ['name' => $owner->name, 'email' => 'elsewhere@example.test'])
            ->assertSessionHasErrorsIn('updateProfileInformation', 'email');

        // The name can still be changed with the same address.
        $this->actingAs($owner)->put('/user/profile-information', ['name' => 'Renamed', 'email' => strtoupper($owner->email)])
            ->assertSessionHasNoErrors();
        $this->assertSame('Renamed', $owner->fresh()->name);
    }

    public function test_every_automatic_link_is_audited(): void
    {
        $owner = $this->owner();
        $member = $this->memberOf($owner, 'viewer');
        $record = $this->employeeIn($owner->currentTeam, null, ['email' => $member->email]);

        event(new Login('web', $member, false));

        $this->assertSame($member->id, $record->fresh()->user_id);
        $this->assertTrue(HrAuditLog::withoutTeamScope(fn () => HrAuditLog::query()
            ->where('action', 'employee.linked_by_email')->where('subject_id', $record->id)->exists()));
    }

    public function test_an_infodot_sign_in_brings_infodots_verified_address_here(): void
    {
        $user = User::factory()->withPersonalTeam()->create(['email' => 'old@example.test', 'infodot_user_uuid' => 'p-1']);

        app(HrProvisioner::class)->afterSignIn($user, ['sub' => 'p-1', 'email' => 'New@Example.test', 'name' => 'P']);
        $this->assertSame('new@example.test', $user->fresh()->email);
        $this->assertNotNull($user->fresh()->email_verified_at);

        // Never onto an address another account holds, and never for someone else's identity.
        User::factory()->create(['email' => 'taken@example.test']);
        app(HrProvisioner::class)->afterSignIn($user->fresh(), ['sub' => 'p-1', 'email' => 'taken@example.test', 'name' => 'P']);
        $this->assertSame('new@example.test', $user->fresh()->email);
        app(HrProvisioner::class)->afterSignIn($user->fresh(), ['sub' => 'someone-else', 'email' => 'third@example.test', 'name' => 'P']);
        $this->assertSame('new@example.test', $user->fresh()->email);
    }

    // ── T-01 ─────────────────────────────────────────────────────────────────

    public function test_an_oidc_sign_in_removes_a_person_infodot_no_longer_lists(): void
    {
        $owner = $this->owner();
        $team = $this->company($owner);
        $leaver = $this->joined($team, 'admin', 'leaver-uuid');
        $this->members['leaver-uuid'] = null;

        app(HrProvisioner::class)->afterSignIn($leaver, ['sub' => 'leaver-uuid', 'email' => $leaver->email, 'name' => 'L']);

        // EA-9 (NEW-3): the first answer only shuts them out; a confirming answer a minute later removes them.
        $this->assertTrue($leaver->fresh()->belongsToTeam($team));
        $this->assertNotSame($team->id, $leaver->fresh()->current_team_id);
        $this->travel(61)->seconds();
        app(HrProvisioner::class)->afterSignIn($leaver->fresh(), ['sub' => 'leaver-uuid', 'email' => $leaver->email, 'name' => 'L']);

        $this->assertFalse($leaver->fresh()->belongsToTeam($team));
        $this->assertNotSame($team->id, $leaver->fresh()->current_team_id);
        $this->assertTrue(HrAuditLog::withoutTeamScope(fn () => HrAuditLog::query()->where('team_id', $team->id)
            ->where('action', 'membership.revoked_by_infodot')->exists()));
    }

    public function test_roles_follow_infodot_and_an_unclear_answer_changes_nothing(): void
    {
        $owner = $this->owner();
        $team = $this->company($owner);
        $person = $this->joined($team, 'admin', 'person-uuid');

        $this->members['person-uuid'] = ['role' => 'member'];
        app(HrProvisioner::class)->afterSignIn($person, ['sub' => 'person-uuid', 'email' => $person->email, 'name' => 'P']);
        $this->assertSame('viewer', $person->fresh()->teamRole($team)?->key);

        // An InfoDot that does not answer `member` (or any failure) is "unknown": access is left as it is.
        $this->infodotKnowsMembership = false;
        $this->members['person-uuid'] = null;
        cache()->flush();
        app(HrProvisioner::class)->afterSignIn($person->fresh(), ['sub' => 'person-uuid', 'email' => $person->email, 'name' => 'P']);
        $this->assertTrue($person->fresh()->belongsToTeam($team));
    }

    public function test_a_removed_person_is_stopped_on_their_next_request_not_only_at_sign_in(): void
    {
        $owner = $this->owner();
        $team = $this->company($owner);
        $person = $this->joined($team, 'admin', 'person-uuid');
        $this->members['person-uuid'] = ['role' => 'admin'];

        $this->actingAs($person)->get(route('employees.index'))->assertOk();

        $this->members['person-uuid'] = null;
        cache()->flush();

        $this->actingAs($person)->get(route('employees.index'))->assertRedirect(route('dashboard'));
        $this->assertTrue($person->fresh()->belongsToTeam($team), 'shut out at once, removed only once confirmed');

        $this->travel(61)->seconds();
        $person->fresh()->switchTeam($team);
        $this->actingAs($person->fresh())->get(route('employees.index'))->assertRedirect(route('dashboard'));
        $this->assertFalse($person->fresh()->belongsToTeam($team));
    }

    public function test_an_unclear_answer_is_asked_once_a_minute_not_on_every_request(): void
    {
        $owner = $this->owner();
        $team = $this->company($owner);
        $person = $this->joined($team, 'admin', 'person-uuid');
        $this->infodotKnowsMembership = false;

        foreach (range(1, 3) as $ignored) {
            $this->actingAs($person)->get(route('employees.index'))->assertOk();
        }

        $asks = collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'member=person-uuid'))->count();
        $this->assertSame(1, $asks);
        $this->assertTrue($person->fresh()->belongsToTeam($team));
    }

    public function test_a_local_owner_who_left_hands_the_company_to_an_infodot_confirmed_admin(): void
    {
        $owner = $this->owner();
        $team = $this->company($owner);
        $admin = $this->joined($team, 'admin', 'admin-uuid');
        $this->members['owner-uuid'] = null;
        $this->members['admin-uuid'] = ['role' => 'admin'];

        app(HrProvisioner::class)->afterSignIn($owner, ['sub' => 'owner-uuid', 'email' => $owner->email, 'name' => 'O']);
        $this->assertSame($owner->id, $team->fresh()->user_id, 'not yet: one answer is not enough');
        $this->travel(61)->seconds();
        app(HrProvisioner::class)->afterSignIn($owner->fresh(), ['sub' => 'owner-uuid', 'email' => $owner->email, 'name' => 'O']);

        $this->assertSame($admin->id, $team->fresh()->user_id);
        $this->assertFalse($owner->fresh()->belongsToTeam($team->fresh()));
    }

    public function test_a_passing_suspension_in_infodot_changes_nothing(): void
    {
        // EA-9 (NEW-3): one "not a member" answer, then "member" again: no membership or ownership changes.
        $owner = $this->owner();
        $team = $this->company($owner);
        $this->joined($team, 'admin', 'admin-uuid');
        $this->members['admin-uuid'] = ['role' => 'admin'];
        $this->members['owner-uuid'] = null;

        app(HrProvisioner::class)->afterSignIn($owner, ['sub' => 'owner-uuid', 'email' => $owner->email, 'name' => 'O']);
        $this->members['owner-uuid'] = ['role' => 'owner'];
        $this->travel(61)->seconds();
        app(HrProvisioner::class)->afterSignIn($owner->fresh(), ['sub' => 'owner-uuid', 'email' => $owner->email, 'name' => 'O']);
        $this->members['owner-uuid'] = null;
        $this->travel(61)->seconds();
        app(HrProvisioner::class)->afterSignIn($owner->fresh(), ['sub' => 'owner-uuid', 'email' => $owner->email, 'name' => 'O']);

        $this->assertSame($owner->id, $team->fresh()->user_id, 'the earlier suspension was forgotten when InfoDot said member again');
    }

    public function test_an_owner_who_left_with_no_confirmed_successor_is_shut_out(): void
    {
        // EA-9 (NEW-2a): nothing can be handed over, so the data stays put but the leaver cannot act in the company.
        $owner = $this->owner();
        $team = $this->company($owner);
        $this->employeeIn($team);
        $this->members['owner-uuid'] = null;

        $this->actingAs($owner->fresh())->get(route('employees.index'))->assertRedirect(route('dashboard'));
        $this->travel(61)->seconds();
        $owner->fresh()->switchTeam($team);
        $this->actingAs($owner->fresh())->get(route('employees.index'))->assertRedirect(route('dashboard'));
        $this->assertSame($owner->id, $team->fresh()->user_id);
    }

    public function test_the_hr_export_of_an_employees_file_is_closed_to_someone_infodot_removed(): void
    {
        // EA-9 (NEW-1): the administrator's export goes through the membership check like every HR page.
        $owner = $this->owner();
        $team = $this->company($owner);
        $admin = $this->joined($team, 'admin', 'admin-uuid');
        $record = $this->employeeIn($team);
        $this->members['admin-uuid'] = null;

        $this->actingAs($admin)->get(route('employees.personal-data', $record))->assertRedirect(route('dashboard'));
    }

    // ── T-02 ─────────────────────────────────────────────────────────────────

    public function test_members_of_an_infodot_company_are_managed_in_infodot_only(): void
    {
        $owner = $this->owner();
        $personal = $owner->currentTeam;
        $team = $this->company($owner);

        foreach (['addTeamMember', 'updateTeamMember', 'removeTeamMember'] as $ability) {
            $this->assertFalse(Gate::forUser($owner)->allows($ability, $team), $ability.' on an InfoDot company');
            $this->assertTrue(Gate::forUser($owner)->allows($ability, $personal), $ability.' on a team InfoDot does not manage');
        }
    }

    // ── T-04 ─────────────────────────────────────────────────────────────────

    public function test_with_infodot_sign_in_a_personal_workspace_is_not_an_employer(): void
    {
        config(['dotsso.enabled' => true]);

        $person = User::factory()->withPersonalTeam()->create();
        $profile = ProfessionalProfile::forceCreate(['user_id' => $person->id, 'visibility' => 'employers', 'handle' => 'abcde12345']);
        $somebody = User::factory()->withPersonalTeam()->create();

        $this->actingAs($somebody)->get(route('people.show', $profile->handle))->assertNotFound();
        $this->actingAs($somebody)->get(route('hiring.index'))->assertForbidden();

        // A role written in a personal workspace (before this rule) never reaches the public board.
        $role = Vacancy::forceCreate(['team_id' => $somebody->currentTeam->id, 'title' => 'Collector', 'description' => 'x', 'work_type' => 'full_time',
            'arrangement' => 'remote', 'pay_basis' => 'undisclosed', 'currency' => 'ZAR', 'openings' => 1, 'status' => 'published', 'published_at' => now()]);
        $this->assertFalse(Vacancy::query()->openToPublic()->withoutGlobalScopes()->whereKey($role->id)->exists());

        // A company InfoDot knows recruits as before.
        $owner = User::factory()->withPersonalTeam()->create();
        $company = $this->company($owner);
        $this->members['owner-uuid'] = ['role' => 'owner'];
        HrGrant::query()->delete();
        $this->actingAs($owner->fresh())->get(route('hiring.index'))->assertOk();
        $this->assertTrue($company->recruits());
    }

    // ── S-04 ─────────────────────────────────────────────────────────────────

    public function test_the_legacy_handoff_joins_infodots_global_sign_out(): void
    {
        Http::fake(['https://infodot.test/api/ecosystem/redeem' => Http::response([
            'user' => ['id' => 7, 'uuid' => 'handoff-uuid', 'name' => 'Amara', 'email' => 'amara@example.test', 'email_verified' => true],
            'teams' => [],
        ])]);

        $this->post(route('ecosystem.auth'), ['token' => 't'], ['Origin' => 'https://infodot.test'])->assertRedirect();

        $this->assertSame('handoff-uuid', session('dotsso.session.sub'));
        $this->assertIsInt(session('dotsso.session.at_ms'));
    }
}
