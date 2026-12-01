<?php

namespace Tests\Feature;

use App\Actions\Jetstream\DeleteUser;
use App\Models\AttendanceRecord;
use App\Models\EmployeeCertification;
use App\Models\Engagement;
use App\Models\HrCase;
use App\Models\HrGrant;
use App\Models\LeaveRequest;
use App\Models\Team;
use App\Models\Timesheet;
use App\Models\TrainingRecord;
use App\Services\Hr\Cases;
use App\Services\Hr\Lifecycle;
use App\Services\Hr\PayrollInputs;
use App\Services\Hr\Workforce;
use App\Support\Hr\HrAccess;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Laravel\Jetstream\Http\Livewire\DeleteTeamForm;
use Livewire\Livewire;
use RuntimeException;
use Tests\Concerns\BuildsHrTeams;
use Tests\TestCase;

/**
 * EA-2 (enterprise readiness audit, data integrity): regression tests for D-02, F-01, F-02, F-03, F-07, F-12, T-05, T-06, T-07.
 */
class Ea2IntegrityTest extends TestCase
{
    use BuildsHrTeams;
    use RefreshDatabase;

    // ── D-02 ─────────────────────────────────────────────────────────────────

    public function test_a_team_holding_employment_records_cannot_be_deleted_by_any_route(): void
    {
        $owner = $this->owner();
        $company = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Co', 'personal_team' => false]);
        $owner->switchTeam($company);
        $record = $this->employeeIn($company, null, ['email' => 'a@example.test']);

        $this->assertFalse(Gate::forUser($owner)->allows('delete', $company));
        try {
            Livewire::actingAs($owner)->test(DeleteTeamForm::class, ['team' => $company])->call('deleteTeam');
        } catch (\Throwable) {
            // refused: either way, nothing may be removed
        }
        $this->assertNotNull(Team::find($company->id));
        $this->assertNotNull($record->fresh());

        // Deleting the owner's account would have taken the team with it: refused before anything is removed.
        try {
            app(DeleteUser::class)->delete($owner->fresh());
            $this->fail('account deletion should have been refused');
        } catch (ValidationException) {
            // expected
        }
        $this->assertNotNull($owner->fresh());
        $this->assertNotNull($record->fresh());
    }

    public function test_a_team_without_records_is_still_deleted_and_the_deletion_is_audited(): void
    {
        $owner = $this->owner();
        $empty = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Empty', 'personal_team' => false]);

        $this->assertTrue(Gate::forUser($owner)->allows('delete', $empty));
        Livewire::actingAs($owner)->test(DeleteTeamForm::class, ['team' => $empty])->call('deleteTeam');

        $this->assertNull(Team::find($empty->id));
        $this->assertDatabaseHas('hr_audit_log', ['action' => 'team.deleted', 'team_id' => $empty->id]);
    }

    public function test_an_infodot_company_is_never_deleted_here(): void
    {
        $owner = $this->owner();
        $company = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Co', 'personal_team' => false, 'infodot_team_uuid' => 'co-uuid']);

        $this->assertFalse(Gate::forUser($owner)->allows('delete', $company));
    }

    // ── F-01 / F-03 ──────────────────────────────────────────────────────────

    public function test_removing_an_employee_breaks_no_page_and_blocks_no_payroll_sign_off(): void
    {
        $owner = $this->owner();
        $team = $owner->currentTeam;
        $gone = $this->employeeIn($team, null, ['first_name' => 'Gone', 'last_name' => 'Person']);
        $this->actingAs($owner);

        app(Lifecycle::class)->start($gone, 'offboarding', $owner->id, []);
        (new TrainingRecord)->forceFill(['team_id' => $team->id, 'employee_id' => $gone->id, 'title' => 'First aid', 'kind' => array_key_first(TrainingRecord::KINDS), 'status' => 'requested'])->save();
        (new Timesheet)->forceFill(['team_id' => $team->id, 'employee_id' => $gone->id, 'week_start' => now()->startOfWeek()->subWeek()->toDateString(), 'status' => 'submitted', 'worked_minutes' => 60, 'overtime_minutes' => 0, 'submitted_at' => now()])->save();
        $pending = $this->leaveFor($gone, now()->startOfMonth()->addDays(2), now()->startOfMonth()->addDays(3));

        $this->delete(route('employees.destroy', $gone))->assertRedirect();

        foreach (['lifecycle.index', 'training.index', 'timesheets.index', 'leave-requests.index', 'payroll.index', 'dashboard'] as $page) {
            $this->get(route($page))->assertOk();
        }

        $this->assertSame(LeaveRequest::STATUS_CANCELLED, $pending->fresh()->status, 'pending leave of a removed person is cancelled');
        $this->assertDatabaseHas('hr_audit_log', ['action' => 'leave.cancelled_on_removal', 'subject_id' => $pending->id]);

        $from = CarbonImmutable::now()->startOfMonth()->subMonth();
        $checks = app(PayrollInputs::class)->checks($from, CarbonImmutable::now()->endOfMonth());
        $this->assertSame(['timesheets' => 0, 'leave' => 0, 'clockedIn' => 0], $checks);
    }

    // ── F-02 / F-07 ──────────────────────────────────────────────────────────

    public function test_a_timesheet_is_approved_on_the_hours_as_corrected_and_only_once(): void
    {
        $owner = $this->owner();
        $staff = $this->memberOf($owner, 'viewer');
        $person = $this->employeeIn($owner->currentTeam, $staff);
        $this->actingAs($owner);
        $work = app(Workforce::class);
        $week = now()->startOfWeek()->subWeek();

        $stretch = $work->record($person, ['clock_in_at' => $week->copy()->setTime(8, 0)->toDateTimeString(), 'clock_out_at' => $week->copy()->setTime(10, 0)->toDateTimeString()], $owner->id);
        $sheet = $work->submit($person, $week);
        $work->record($person, ['clock_in_at' => $week->copy()->setTime(8, 0)->toDateTimeString(), 'clock_out_at' => $week->copy()->setTime(17, 0)->toDateTimeString()], $owner->id, $stretch);

        $stale = $sheet->fresh();
        $work->decide($sheet->fresh(), true, null, $owner->id);
        $this->assertSame(540, (int) $sheet->fresh()->worked_minutes);

        $this->expectException(RuntimeException::class);
        $work->decide($stale, false, 'late double click', $owner->id);
    }

    public function test_training_completed_twice_records_one_certification(): void
    {
        $owner = $this->owner();
        $person = $this->employeeIn($owner->currentTeam);
        $training = (new TrainingRecord)->forceFill(['team_id' => $owner->currentTeam->id, 'employee_id' => $person->id, 'title' => 'Forklift', 'kind' => array_key_first(TrainingRecord::KINDS), 'status' => 'planned', 'certification_name' => 'Forklift licence']);
        $training->save();

        $done = ['completed_on' => now()->toDateString()];
        $this->actingAs($owner)->post(route('training.complete', $training), $done)->assertRedirect();
        $this->actingAs($owner)->post(route('training.complete', $training), $done)->assertStatus(422);

        $this->assertSame(1, EmployeeCertification::query()->where('employee_id', $person->id)->count());
    }

    public function test_a_case_decided_twice_at_once_is_decided_once(): void
    {
        $owner = $this->owner();
        $person = $this->employeeIn($owner->currentTeam);
        $this->actingAs($owner);
        $cases = app(Cases::class);
        $case = $cases->open($owner->currentTeam, ['type' => 'disciplinary', 'category' => 'misconduct', 'employee_id' => $person->id, 'title' => 'T', 'summary' => 'S'], $owner);

        $first = HrCase::query()->findOrFail($case->id);
        $second = HrCase::query()->findOrFail($case->id); // read before the first decision lands
        $outcome = array_key_first(HrCase::OUTCOMES['disciplinary']);

        $cases->decide($first, $outcome, 'Reasons', false, null, $owner);
        try {
            $cases->decide($second, $outcome, 'Reasons again', false, null, $owner);
            $this->fail('the second decision should have been refused');
        } catch (ValidationException) {
            // expected
        }

        $this->assertSame(1, HrCase::query()->findOrFail($case->id)->entries()->where('kind', 'outcome')->count());
    }

    // ── T-05 / T-06 / T-07 ───────────────────────────────────────────────────

    public function test_an_administrator_cannot_read_a_case_they_are_a_party_to(): void
    {
        $owner = $this->owner();
        $admin = $this->memberOf($owner, 'admin');
        $adminRecord = $this->employeeIn($owner->currentTeam, $admin);
        $complainant = $this->employeeIn($owner->currentTeam);
        $this->actingAs($owner);
        $case = app(Cases::class)->open($owner->currentTeam, ['type' => 'grievance', 'category' => 'treatment', 'employee_id' => $complainant->id, 'respondent_employee_id' => $adminRecord->id, 'title' => 'T', 'summary' => 'S'], $owner);

        $adminAccess = HrAccess::current($admin->fresh());
        $this->assertFalse($adminAccess->canSeeCase($case));
        $this->assertFalse($adminAccess->visibleCases()->whereKey($case->id)->exists());
        $this->assertTrue(HrAccess::current($owner->fresh())->canSeeCase($case), 'the owner keeps every case');
    }

    public function test_a_supervisor_never_records_their_own_hours_or_books_their_own_training(): void
    {
        $owner = $this->owner();
        $supervisor = $this->memberOf($owner, 'viewer');
        HrGrant::create(['team_id' => $owner->currentTeam->id, 'user_id' => $supervisor->id, 'capability' => HrGrant::SUPERVISOR, 'granted_by' => $owner->id]);
        $own = $this->employeeIn($owner->currentTeam, $supervisor);
        $day = now()->subDay();

        $this->actingAs($supervisor)->post(route('attendance.store'), [
            'employee_id' => $own->id, 'clock_in_at' => $day->copy()->setTime(8, 0)->format('Y-m-d\TH:i'), 'clock_out_at' => $day->copy()->setTime(18, 0)->format('Y-m-d\TH:i'),
        ])->assertSessionHas('error');
        $this->assertSame(0, AttendanceRecord::query()->where('employee_id', $own->id)->count());

        $this->actingAs($supervisor)->post(route('training.store'), [
            'employee_id' => $own->id, 'title' => 'Conference', 'kind' => array_key_first(TrainingRecord::KINDS),
        ])->assertSessionHas('error');
        $this->assertSame(0, TrainingRecord::query()->where('employee_id', $own->id)->count());
    }

    public function test_a_new_contractor_cannot_reuse_an_address_already_in_the_business(): void
    {
        $owner = $this->owner();
        $this->employeeIn($owner->currentTeam, null, ['email' => 'taken@example.test']);

        $this->actingAs($owner)->post(route('contractors.store'), [
            'first_name' => 'New', 'last_name' => 'Contractor', 'email' => 'Taken@Example.test',
            'kind' => array_key_first(Engagement::KINDS), 'title' => 'Bookkeeping', 'rate_basis' => array_key_first(Engagement::RATE_BASES), 'starts_on' => now()->toDateString(),
        ])->assertSessionHasErrors('email');
    }
}
