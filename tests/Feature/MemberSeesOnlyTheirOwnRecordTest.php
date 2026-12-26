<?php

namespace Tests\Feature;

use App\Actions\Ecosystem\RecheckCompanyMembership;
use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Models\Employee;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Owner, 2026-12-25: an ordinary InfoDot member sees only their own record and leave here; a manager keeps the employee list. InfoDot's older
 * `role` word is "editor" for both, so the exact `infodot_role` decides.
 */
class MemberSeesOnlyTheirOwnRecordTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    private const PERSON = '22222222-2222-4222-8222-222222222222';

    private Team $team;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = User::factory()->withPersonalTeam()->create();
        $this->team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Acme', 'personal_team' => false, 'infodot_team_uuid' => self::COMPANY]);
        $this->person = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::PERSON]);
        config(['ecosystem.infodot.secret' => 'test-secret', 'ecosystem.infodot.companies_url' => 'https://infodot.test/api/companies', 'hr.entitlement_check' => true]);
    }

    private function signIn(string $role, ?string $exact): string
    {
        app(SyncTeamsFromInfoDot::class)($this->person->fresh(), ['teams' => [[
            'uuid' => self::COMPANY, 'name' => 'Acme', 'personal' => false, 'role' => $role, 'infodot_role' => $exact, 'entitled' => true,
        ]], 'current_team_uuid' => self::COMPANY]);

        return $this->roleHere();
    }

    /** @param  array<string, mixed>  $member */
    private function recheck(array $member): string
    {
        Cache::flush();
        Http::fake(['infodot.test/*' => Http::response(['company' => ['uuid' => self::COMPANY], 'member' => $member])]);
        app(RecheckCompanyMembership::class)($this->person->fresh());

        return $this->roleHere();
    }

    private function roleHere(): string
    {
        return $this->person->fresh()->teamRole($this->team->fresh())->key;
    }

    public function test_the_exact_role_decides_and_never_raises_what_the_older_word_says(): void
    {
        $expected = [
            ['owner', 'owner', 'admin'], ['admin', 'admin', 'admin'], ['editor', 'manager', 'editor'], ['editor', 'member', 'viewer'],
            ['editor', 'something new', 'viewer'], ['editor', null, 'editor'], ['viewer', 'manager', 'viewer'], ['', null, 'viewer'],
        ];

        foreach ($expected as [$role, $exact, $here]) {
            $this->assertSame($here, SyncTeamsFromInfoDot::localRole($role, $exact), $role.' / '.($exact ?? 'not sent'));
        }
    }

    public function test_a_member_sees_only_their_own_record_and_a_manager_sees_the_list(): void
    {
        $colleague = Employee::factory()->create(['team_id' => $this->team->id]);
        $mine = Employee::factory()->create(['team_id' => $this->team->id, 'user_id' => $this->person->id]);

        $this->assertSame('viewer', $this->signIn('editor', 'member'));
        $this->actingAs($this->person->fresh())->get(route('employees.show', $colleague))->assertStatus(403);
        $this->actingAs($this->person->fresh())->get(route('employees.show', $mine))->assertOk();
        $this->actingAs($this->person->fresh())->get(route('employees.index'))->assertDontSee($colleague->last_name);

        $this->assertSame('editor', $this->signIn('editor', 'manager'));
        $this->actingAs($this->person->fresh())->get(route('employees.index'))->assertOk()->assertSee($colleague->last_name);
    }

    public function test_the_check_during_a_session_lowers_a_manager_who_became_a_member(): void
    {
        $this->signIn('editor', 'manager');

        $this->assertSame('viewer', $this->recheck(['role' => 'editor', 'infodot_role' => 'member']));
    }

    public function test_an_older_answer_without_the_exact_role_never_turns_a_member_into_a_manager(): void
    {
        $this->signIn('editor', 'member');

        $this->assertSame('viewer', $this->recheck(['role' => 'editor']));
    }

    public function test_an_older_answer_leaves_a_manager_as_they_are(): void
    {
        $this->signIn('editor', 'manager');

        $this->assertSame('editor', $this->recheck(['role' => 'editor']));
    }

    public function test_a_member_made_a_manager_in_infodot_is_a_manager_here_at_the_next_check(): void
    {
        $this->signIn('editor', 'member');

        $this->assertSame('editor', $this->recheck(['role' => 'editor', 'infodot_role' => 'manager']));
    }
}
