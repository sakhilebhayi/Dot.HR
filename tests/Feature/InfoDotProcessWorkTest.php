<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\InfoDotWork;
use App\Models\LifecycleChecklist;
use App\Models\LifecycleTask;
use App\Models\Team;
use App\Models\User;
use App\Services\Hr\Lifecycle;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsHrTeams;
use Tests\TestCase;

/**
 * Work contract 0.4.1 in Dot.HR (InfoDot knowledge to execution, Phase 3): a process step starts an onboarding or
 * offboarding checklist for the person the step names, once, shows where it came from, reports to InfoDot as HR works
 * it, and is refused for someone who is not an HR administrator of that business here.
 */
class InfoDotProcessWorkTest extends TestCase
{
    use BuildsHrTeams;
    use RefreshDatabase;

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    private const OWNER = '22222222-2222-4222-8222-222222222222';

    private const STARTER = '33333333-3333-4333-8333-333333333333';

    private const EDITOR = '44444444-4444-4444-8444-444444444444';

    private FakeHub $hub;

    private Team $team;

    private User $owner;

    private Employee $employee;

    private string $source;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        config([
            'hr.entitlement_check' => false,
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'hr',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => Str::random(40),
        ]);

        $this->hub = (new FakeHub)->install();

        $this->owner = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::OWNER]);
        $this->team = Team::factory()->create(['user_id' => $this->owner->id, 'personal_team' => false, 'name' => 'Northwind', 'infodot_team_uuid' => self::COMPANY]);
        $this->owner->forceFill(['current_team_id' => $this->team->id])->save();

        $starter = User::factory()->create(['infodot_user_uuid' => self::STARTER]);
        $this->team->users()->attach($starter, ['role' => 'viewer']);
        $this->employee = $this->employeeIn($this->team, $starter, ['first_name' => 'Lerato', 'last_name' => 'Mokgosi']);

        $this->says(self::OWNER, 'Olu', 'owner');
        $this->says(self::STARTER, 'Lerato', 'viewer');
        $this->source = 'infodot:process-step:'.Str::uuid();
    }

    /** What InfoDot says about a person in Northwind. */
    private function says(string $uuid, string $name, string $role): void
    {
        $this->hub->people[$uuid] = [
            'contract' => 1, 'platform' => 'hr',
            'person' => ['uuid' => $uuid, 'status' => 'active', 'name' => $name, 'email' => Str::lower($name).'@example.test', 'email_verified' => true],
            'active_company_uuid' => self::COMPANY,
            'companies' => [['uuid' => self::COMPANY, 'name' => 'Northwind', 'personal' => false, 'role' => $role, 'infodot_role' => $role === 'editor' ? 'manager' : $role,
                'access' => ['allowed' => true, 'reason' => null]]],
        ];
    }

    /** @param  array<string, mixed>  $order */
    private function send(string $for = self::OWNER, array $order = [], string $company = self::COMPANY): TestResponse
    {
        $pass = $this->hub->pass(['aud' => 'hr', 'sub' => $for, 'use' => 'on_behalf', 'company' => $company, 'role' => 'owner', 'scope' => 'work.create']);

        return $this->withToken($pass)->postJson('/api/connect/v1/work', array_filter($order + [
            'source' => $this->source,
            'kind' => 'onboarding',
            'title' => 'Welcome the new starter',
            'assignee' => self::STARTER,
            'due_on' => '2026-12-14',
            'link' => 'https://infodot.test/business/x/processes/runs/1#step-2',
            'context' => 'Taking on staff (step 2)',
        ], fn ($value) => $value !== null));
    }

    private function checklist(): LifecycleChecklist
    {
        return LifecycleChecklist::withoutTeamScope(fn () => LifecycleChecklist::where('employee_id', $this->employee->id)->with('tasks')->latest('id')->firstOrFail());
    }

    public function test_a_step_starts_one_onboarding_checklist_for_the_person_it_names(): void
    {
        $first = $this->send()->assertCreated()->assertJson(['source' => $this->source, 'status' => 'open']);
        $this->send()->assertCreated();

        $this->assertSame(1, LifecycleChecklist::withoutTeamScope(fn () => LifecycleChecklist::count()), 'A step sent twice starts one checklist.');
        $this->assertSame(1, InfoDotWork::count());
        $checklist = $this->checklist();
        $this->assertSame('onboarding', $checklist->process);
        $this->assertSame('2026-12-14', $checklist->due_on->toDateString());
        $this->assertGreaterThan(0, $checklist->tasks->count(), 'The business\'s own onboarding steps are used.');
        $first->assertJson(['ref' => (string) $checklist->id, 'url' => route('lifecycle.show', $checklist)]);
    }

    public function test_a_checklist_hr_already_started_is_joined_not_doubled(): void
    {
        $byHand = app(Lifecycle::class)->start($this->employee, 'offboarding', $this->owner->id);

        $this->send(order: ['kind' => 'offboarding'])->assertCreated()->assertJson(['ref' => (string) $byHand->id]);

        $this->assertSame(1, LifecycleChecklist::withoutTeamScope(fn () => LifecycleChecklist::count()));
    }

    public function test_working_the_checklist_reports_started_then_done_with_who_finished_it(): void
    {
        $this->send()->assertCreated();
        $checklist = $this->checklist();

        $this->actingAs($this->owner);
        $hrTask = $checklist->tasks->firstWhere('owner', 'hr');
        $this->assertInstanceOf(LifecycleTask::class, $hrTask);
        $this->post(route('lifecycle.tasks.toggle', $hrTask))->assertRedirect();
        app()->terminate();
        $this->assertSame('started', $this->hub->workUpdates[0]['status'] ?? null);

        $this->post(route('lifecycle.finish', $checklist))->assertRedirect();
        app()->terminate();

        $last = end($this->hub->workUpdates);
        $this->assertSame($this->source, $last['source']);
        $this->assertSame('done', $last['status']);
        $this->assertSame(self::OWNER, $last['done_by']);
    }

    public function test_cancelling_the_checklist_hands_the_step_back(): void
    {
        $this->send()->assertCreated();

        $this->actingAs($this->owner)->post(route('lifecycle.cancel', $this->checklist()))->assertRedirect();
        app()->terminate();

        $this->assertSame('cancelled', end($this->hub->workUpdates)['status']);
    }

    public function test_someone_who_is_not_an_hr_administrator_is_refused(): void
    {
        $editor = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::EDITOR]);
        $this->team->users()->attach($editor, ['role' => 'editor']);
        $this->says(self::EDITOR, 'Ed', 'editor');

        $this->send(self::EDITOR)->assertStatus(422)->assertExactJson(['error' => 'refused', 'reason' => 'not_allowed']);
        $this->assertSame(0, LifecycleChecklist::withoutTeamScope(fn () => LifecycleChecklist::count()));
        $this->assertSame(0, InfoDotWork::count());
    }

    public function test_the_step_must_name_an_employee_and_a_kind(): void
    {
        $this->send(order: ['assignee' => null])->assertStatus(422)->assertJsonPath('reason', 'assignee_needed');
        $this->send(order: ['assignee' => '55555555-5555-4555-8555-555555555555'])->assertStatus(422)->assertJsonPath('reason', 'not_on_record');
        $this->send(order: ['kind' => null])->assertStatus(422)->assertJsonPath('reason', 'kind_unknown');
        $this->send(order: ['kind' => 'promotion'])->assertStatus(422)->assertJsonPath('reason', 'kind_unknown');
        $this->send(company: '99999999-9999-4999-8999-999999999999')->assertStatus(422)->assertJsonPath('reason', 'company_not_here');

        $this->employee->forceFill(['status' => 'terminated'])->save();
        $this->send()->assertStatus(422)->assertJsonPath('reason', 'not_on_record');

        $this->assertSame(0, InfoDotWork::count());
    }

    public function test_the_status_check_answers_for_this_business_only(): void
    {
        $this->send()->assertCreated();
        $pass = $this->hub->pass(['aud' => 'hr', 'scope' => 'work.read']);

        $this->withToken($pass)->postJson('/api/connect/v1/work/status', ['company' => self::COMPANY, 'sources' => [$this->source]])
            ->assertOk()->assertJsonPath("work.{$this->source}.status", 'open');
        $this->withToken($pass)->postJson('/api/connect/v1/work/status', ['company' => '99999999-9999-4999-8999-999999999999', 'sources' => [$this->source]])
            ->assertOk()->assertJsonPath('work', []);

        LifecycleChecklist::withoutTeamScope(fn () => $this->checklist()->delete());
        $this->withToken($pass)->postJson('/api/connect/v1/work/status', ['company' => self::COMPANY, 'sources' => [$this->source]])
            ->assertOk()->assertJsonPath("work.{$this->source}.status", 'cancelled');
    }

    public function test_the_checklist_page_says_where_it_came_from(): void
    {
        $this->send()->assertCreated();

        $this->actingAs($this->owner)->get(route('lifecycle.show', $this->checklist()))->assertOk()
            ->assertSee('Started from a business process in InfoDot: Taking on staff (step 2).')
            ->assertSee('https://infodot.test/business/x/processes/runs/1#step-2', false)->assertSee('Help with this step')->assertSee($this->help(), false);
    }

    public function test_only_a_step_from_infodot_has_help(): void
    {
        $this->send()->assertCreated();
        $work = InfoDotWork::where('source', $this->source)->firstOrFail();
        $this->assertSame($this->help(), $work->stepHelpUrl());

        foreach ([['link' => null], ['link' => 'http://infodot.test/x'], ['link' => 'javascript:alert(1)'], ['source' => 'brain:action:'.Str::uuid()]] as $change) {
            $this->assertNull((clone $work)->forceFill($change)->stepHelpUrl());
        }
    }

    private function help(): string
    {
        return 'https://infodot.test/steps/'.Str::afterLast($this->source, ':').'/help';
    }
}
