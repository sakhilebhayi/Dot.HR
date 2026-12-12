<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * GET /api/connect/v1/summary: counts of a business's people work for those who may see the whole team, never a person.
 */
class ConnectHrSummaryTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    private const OWNER = '22222222-2222-4222-8222-222222222222';

    private const MANAGER = '33333333-3333-4333-8333-333333333333';

    private const EMPLOYEE = '44444444-4444-4444-8444-444444444444';

    private const STRANGER = '55555555-5555-4555-8555-555555555555';

    private FakeHub $hub;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['ecosystem.infodot.entitlement_check' => false, 'dotconnect.enabled' => true, 'dotconnect.platform' => 'hr', 'dotconnect.hub' => FakeHub::URL, 'dotconnect.secret' => Str::random(40)]);
        $this->hub = (new FakeHub)->install();

        $owner = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::OWNER]);
        $team = Team::factory()->create(['user_id' => $owner->id, 'personal_team' => false, 'infodot_team_uuid' => self::COMPANY]);
        $manager = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::MANAGER]);
        $team->users()->attach($manager, ['role' => 'editor']);
        $worker = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::EMPLOYEE]);
        $team->users()->attach($worker, ['role' => 'viewer']);
        User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::STRANGER]);

        Employee::withoutTeamScope(function () use ($team, $worker) {
            $staff = fn (array $at = []) => Employee::factory()->create($at + ['team_id' => $team->id, 'first_name' => 'Secret', 'status' => 'active']);
            $away = $staff(['user_id' => $worker->id]);
            $waiting = $staff();
            $staff();
            $gone = $staff(['status' => 'terminated']);

            $leave = fn (Employee $e, array $at) => LeaveRequest::factory()->create($at + ['team_id' => $team->id, 'employee_id' => $e->id, 'reason' => 'Private reason']);
            $leave($away, ['status' => 'approved', 'start_date' => now()->subDay(), 'end_date' => now()->addDay()]);
            $leave($waiting, ['status' => 'pending', 'start_date' => now()->addDays(20), 'end_date' => now()->addDays(21)]);
            $leave($waiting, ['status' => 'approved', 'start_date' => now()->addDays(5), 'end_date' => now()->addDays(6)]);
            $leave($gone, ['status' => 'pending', 'start_date' => now()->addDays(3), 'end_date' => now()->addDays(4)]);
        });
    }

    private function ask(string $person, string $use = 'on_behalf')
    {
        $claims = ['aud' => 'hr', 'azp' => 'brain', 'sub' => $use === 'service' ? 'platform:brain' : $person, 'use' => $use, 'role' => 'owner', 'scope' => 'summary.read']
            + ($use === 'service' ? [] : ['company' => self::COMPANY]);

        return $this->withToken($this->hub->pass($claims))->getJson('/api/connect/v1/summary'.($use === 'service' ? '?company='.self::COMPANY : ''));
    }

    public function test_the_owner_and_a_manager_get_counts_and_never_a_person(): void
    {
        $response = $this->ask(self::OWNER)->assertOk()->assertJsonPath('company_uuid', self::COMPANY);

        $this->assertSame([
            'employees' => 3, 'employees_on_leave_today' => 1, 'leave_requests_waiting_for_a_decision' => 1,
            'approved_leave_starting_in_the_next_14_days' => 1, 'vacancies_open_for_applications' => 0, 'applications_in_progress' => 0,
            'certifications_expired' => 0, 'certifications_expiring_in_the_next_60_days' => 0, 'onboarding_and_leaving_tasks_open' => 0,
        ], $response->json('summary'));
        $this->assertStringNotContainsString('Secret', $response->getContent());
        $this->assertStringNotContainsString('Private reason', $response->getContent());

        $this->assertSame(3, $this->ask(self::MANAGER)->assertOk()->json('summary.employees'));
    }

    public function test_an_employee_an_outsider_and_a_platform_acting_as_itself_get_nothing(): void
    {
        $this->ask(self::EMPLOYEE)->assertNotFound();
        $this->ask(self::STRANGER)->assertNotFound();
        $this->ask(self::OWNER, 'service')->assertNotFound();
    }
}
