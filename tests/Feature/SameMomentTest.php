<?php

namespace Tests\Feature;

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Actions\Hr\DecideLeaveRequest;
use App\Actions\Hr\LeaveStateException;
use App\Actions\Privacy\ErasePerson;
use App\Models\Application;
use App\Models\Employee;
use App\Models\Engagement;
use App\Models\EngagementMilestone;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Offer;
use App\Models\PayrollRun;
use App\Models\Resignation;
use App\Models\Team;
use App\Models\User;
use App\Models\Vacancy;
use App\Services\Hr\Engagements;
use App\Services\Hr\HeaderSearch;
use App\Services\Hr\Leaving;
use App\Services\Recruitment\HireFromOffer;
use App\Support\TakeTurns;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDOException;
use RuntimeException;
use Tests\TestCase;

/**
 * What the second of two people in the same moment gets: each test keeps the copy of the record that person's page had read. The moment itself,
 * with six processes, is tests/fixtures/hr-race.php.
 */
class SameMomentTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->team = $this->owner->currentTeam;
        $this->actingAs($this->owner);
    }

    private function person(string $kind = 'full_time', array $more = []): Employee
    {
        return Employee::factory()->create(['team_id' => $this->team->id, 'position_id' => null, 'employment_type' => $kind] + $more);
    }

    public function test_an_account_made_on_another_screen_a_moment_ago_is_used(): void
    {
        $uuid = '11111111-1111-4111-8111-111111111111';
        $made = app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'New Person', $uuid);

        $this->assertTrue($made->is(app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'New Person', $uuid)));
        // The same address with another InfoDot identity is not the same person.
        $this->assertThrows(fn () => app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'Someone', '22222222-2222-4222-8222-222222222222'));
    }

    public function test_an_address_belongs_to_one_person_accents_included(): void
    {
        $jose = User::factory()->create(['email' => 'jose@example.test']);

        $this->assertTrue($jose->is(User::whoHasTheAddress(' JOSE@example.test ')));
        $this->assertNull(User::whoHasTheAddress('josé@example.test'));
    }

    public function test_erasing_a_person_leaves_the_invitation_of_an_address_that_only_looks_the_same(): void
    {
        // In two businesses: within one, MariaDB takes the second address for the first.
        $other = User::factory()->withPersonalTeam()->create()->currentTeam;
        foreach ([$this->team->id => 'jose@example.test', $other->id => 'josé@example.test'] as $team => $email) {
            DB::table('team_invitations')->insert(['team_id' => $team, 'email' => $email, 'role' => 'viewer']);
        }

        app(ErasePerson::class)(User::factory()->create(['email' => 'jose@example.test']));

        $this->assertSame(['josé@example.test'], DB::table('team_invitations')->pluck('email')->all());
    }

    public function test_one_resignation_from_two_screens(): void
    {
        $person = $this->person();
        $second = Employee::findOrFail($person->id);
        $day = now()->addMonths(2);
        app(Leaving::class)->resign($person, $this->owner, $day, null, null);

        $this->assertThrows(fn () => app(Leaving::class)->resign($second, $this->owner, $day, null, null));
        $this->assertSame(1, Resignation::query()->count());
    }

    public function test_a_piece_of_work_is_decided_once(): void
    {
        $contract = app(Engagements::class)->create($this->person('contractor'), ['kind' => array_key_first(Engagement::KINDS), 'title' => 'Fence', 'rate_basis' => array_key_first(Engagement::RATE_BASES), 'starts_on' => now()->toDateString()], $this->owner->id);
        $milestone = EngagementMilestone::forceCreate(['team_id' => $this->team->id, 'engagement_id' => $contract->id, 'title' => 'Gate', 'status' => 'submitted', 'submitted_at' => now()]);
        $second = EngagementMilestone::findOrFail($milestone->id);
        app(Engagements::class)->decide($milestone, true, null, $this->owner->id);

        $this->assertThrows(fn () => app(Engagements::class)->decide($second, false, null, $this->owner->id), RuntimeException::class);
        $this->assertSame('approved', $milestone->fresh()->status);
    }

    public function test_two_requests_cannot_both_use_the_last_days(): void
    {
        $person = $this->person();
        $type = LeaveType::create(['team_id' => $this->team->id, 'name' => 'Short', 'slug' => 'short', 'annual_days' => 5, 'carry_over_days' => 0, 'is_paid' => true, 'enforce_balance' => true]);
        $monday = now()->startOfYear()->addMonth()->next('Monday');
        [$first, $second] = array_map(fn (int $week) => LeaveRequest::create(['team_id' => $this->team->id, 'employee_id' => $person->id, 'leave_type_id' => $type->id, 'type' => 'short', 'start_date' => $monday->copy()->addWeeks($week), 'end_date' => $monday->copy()->addWeeks($week)->addDays(2), 'status' => 'pending', 'requested_by' => $this->owner->id]), [0, 1]);
        app(DecideLeaveRequest::class)($this->owner, $first, 'approved');

        $this->assertThrows(fn () => app(DecideLeaveRequest::class)($this->owner, $second, 'approved'), LeaveStateException::class);
        $this->assertSame('pending', $second->fresh()->status);
    }

    public function test_the_same_month_is_signed_off_once_until_its_figures_change(): void
    {
        $month = now()->subMonths(3)->startOfMonth();
        $period = ['from' => $month->toDateString(), 'to' => $month->copy()->endOfMonth()->toDateString()];

        $this->post(route('payroll.sign-off'), $period)->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('payroll.sign-off'), $period)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, PayrollRun::query()->count());
    }

    public function test_one_person_with_two_offers_becomes_one_employee(): void
    {
        $candidate = User::factory()->create();
        $offers = array_map(function (int $n) use ($candidate): Offer {
            $role = Vacancy::forceCreate(['team_id' => $this->team->id, 'title' => "Welder {$n}", 'description' => 'x', 'work_type' => 'full_time', 'arrangement' => 'on_site', 'pay_basis' => 'undisclosed', 'openings' => 1, 'status' => 'published', 'created_by' => $this->owner->id]);
            $application = Application::forceCreate(['team_id' => $this->team->id, 'vacancy_id' => $role->id, 'user_id' => $candidate->id, 'stage' => 'offer', 'stage_changed_at' => now()]);

            return Offer::forceCreate(['team_id' => $this->team->id, 'application_id' => $application->id, 'created_by' => $this->owner->id, 'job_title' => 'Welder', 'pay_basis' => 'undisclosed', 'currency' => 'ZAR', 'starts_on' => now()->addMonth()->toDateString(), 'status' => 'sent', 'sent_at' => now()]);
        }, [1, 2]);

        foreach ($offers as $offer) {
            app(HireFromOffer::class)->accept($offer, $candidate);
        }

        $this->assertSame(1, Employee::where('user_id', $candidate->id)->count());
        $this->assertSame(1, DB::table('positions')->where('title', 'Welder')->count());
    }

    public function test_the_database_keeps_one_record_for_one_address_and_forgets_removed_ones(): void
    {
        $first = $this->person('full_time', ['email' => 'thandi@example.test']);
        $this->assertThrows(fn () => DB::transaction(fn () => $this->person('full_time', ['email' => 'thandi@example.test'])), UniqueConstraintViolationException::class);

        $first->delete();
        $this->person('full_time', ['email' => 'thandi@example.test']);

        $this->assertSame(2, Employee::withTrashed()->where('team_id', $this->team->id)->count());
        $this->assertArrayNotHasKey('active_email_hash', (array) DB::table('employees')->first());
    }

    public function test_a_person_is_found_by_first_and_last_name_together(): void
    {
        $this->person('full_time', ['first_name' => 'Thandi', 'last_name' => 'Mokoena']);
        $this->person('full_time', ['first_name' => 'Sipho', 'last_name' => 'Dlamini']);

        $found = json_encode(app(HeaderSearch::class)->search($this->owner, 'thandi mok'));

        $this->assertStringContainsString('Mokoena', $found);
        $this->assertStringNotContainsString('Dlamini', $found);
    }

    public function test_a_very_long_private_answer_is_kept_whole(): void
    {
        $long = str_repeat('é', 40000); // more than 65,535 bytes once encrypted
        $request = LeaveRequest::factory()->create(['team_id' => $this->team->id, 'employee_id' => $this->person()->id, 'reason' => $long]);

        $this->assertSame($long, $request->fresh()->reason);
    }

    /** On a database of its own: inside another transaction, as every other test here is, nothing is tried again. */
    public function test_a_change_the_database_ends_starts_again_and_is_saved(): void
    {
        config(['database.connections.turns' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('turns');

        try {
            Schema::create('things', function ($table) {
                $table->id();
                $table->string('name');
            });
            $thing = new class extends Model
            {
                protected $table = 'things';

                protected $guarded = [];

                public $timestamps = false;
            };
            $thing->fill(['name' => 'old'])->save();
            $tries = 0;

            TakeTurns::on($thing, function () use ($thing, &$tries) {
                $thing->update(['name' => 'new']);
                if (++$tries === 1) {
                    throw new QueryException('turns', 'update things', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
                }
            }, $thing);

            $this->assertSame(2, $tries);
            $this->assertSame('new', DB::table('things')->value('name'));
        } finally {
            DB::setDefaultConnection($default);
            DB::purge('turns');
        }
    }
}
