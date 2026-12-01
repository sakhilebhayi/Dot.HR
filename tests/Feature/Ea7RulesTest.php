<?php

namespace Tests\Feature;

use App\Models\LeaveRequest;
use App\Models\Shift;
use App\Models\Vacancy;
use App\Services\Hr\LeaveCalendar;
use App\Support\Hr\SouthAfricanHolidays;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsHrTeams;
use Tests\TestCase;

/**
 * EA-7 (enterprise readiness audit, business rules): F-06, F-09, F-10, F-11, F-13.
 */
class Ea7RulesTest extends TestCase
{
    use BuildsHrTeams;
    use RefreshDatabase;

    public function test_south_african_public_holidays_are_not_leave_days(): void
    {
        $za = new LeaveCalendar([6, 7], [], 'ZA');

        $this->assertSame(4.0, $za->workingDays('2026-12-14', '2026-12-18'), 'Day of Reconciliation (Wed 16 Dec)');
        $this->assertSame(4.0, $za->workingDays('2026-03-30', '2026-04-06'), 'six weekdays less Good Friday 3 Apr and Family Day 6 Apr');
        $this->assertFalse($za->isWorkingDay('2026-08-10'), "Women's Day 2026 is a Sunday: Monday is the holiday");
        $this->assertTrue((new LeaveCalendar([6, 7], []))->isWorkingDay('2026-12-16'), 'switchable: none counts every weekday');
        $this->assertArrayHasKey('2027-03-26', SouthAfricanHolidays::forYear(2027), 'Good Friday 2027');
    }

    public function test_approved_leave_can_be_taken_back_with_a_reason_the_person_sees(): void
    {
        $owner = $this->owner();
        $staff = $this->memberOf($owner, 'viewer');
        $person = $this->employeeIn($owner->currentTeam, $staff);
        $request = $this->leaveFor($person, now()->addWeeks(2)->startOfWeek(), now()->addWeeks(2)->startOfWeek());
        $this->actingAs($owner)->post(route('leave-requests.approve', $request))->assertRedirect();

        $this->actingAs($staff)->post(route('leave-requests.revoke', $request), ['reason' => 'x'])->assertForbidden();
        $this->actingAs($owner)->post(route('leave-requests.revoke', $request), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($owner)->post(route('leave-requests.revoke', $request), ['reason' => 'Stock-take moved to that week.'])->assertRedirect();

        $this->assertSame(LeaveRequest::STATUS_CANCELLED, $request->fresh()->status);
        $this->assertDatabaseHas('hr_audit_log', ['action' => 'leave.revoked', 'subject_id' => $request->id]);
        $notice = $staff->fresh()->notifications()->where('data->title', 'Your approved leave was taken back')->first();
        $this->assertNotNull($notice);
        $this->assertStringContainsString('Stock-take moved', $notice->data['message']);
    }

    public function test_approving_leave_over_rostered_shifts_says_so(): void
    {
        $owner = $this->owner();
        $staff = $this->memberOf($owner, 'viewer');
        $person = $this->employeeIn($owner->currentTeam, $staff);
        $day = now()->addWeeks(2)->startOfWeek();
        $shift = Shift::forceCreate(['team_id' => $owner->currentTeam->id, 'starts_at' => $day->copy()->setTime(8, 0), 'ends_at' => $day->copy()->setTime(16, 0)]);
        DB::table('shift_assignments')->insert(['team_id' => $owner->currentTeam->id, 'shift_id' => $shift->id, 'employee_id' => $person->id, 'created_at' => now(), 'updated_at' => now()]);
        $request = $this->leaveFor($person, $day, $day);

        $this->actingAs($owner)->post(route('leave-requests.approve', $request))
            ->assertSessionHas('warning', fn (string $w) => str_contains($w, 'rostered on 1 shift'));
    }

    public function test_one_request_covers_at_most_a_year(): void
    {
        $owner = $this->owner();
        $staff = $this->memberOf($owner, 'viewer');
        $person = $this->employeeIn($owner->currentTeam, $staff);

        $this->actingAs($staff)->post(route('leave-requests.store'), [
            'employee_id' => $person->id,
            'leave_type_id' => $this->leaveType($owner->currentTeam)->id,
            'start_date' => now()->addWeek()->toDateString(),
            'end_date' => now()->addYears(30)->toDateString(),
        ])->assertSessionHasErrors('end_date');
    }

    public function test_business_dates_follow_the_business_clock_not_utc(): void
    {
        config(['hr.local_timezone' => 'Africa/Johannesburg']);
        // 23:30 UTC on 1 Dec is already 01:30 on 2 Dec in Johannesburg.
        $this->travelTo(Carbon::parse('2026-12-01 23:30:00', 'UTC'));

        $owner = $this->owner();
        $role = Vacancy::forceCreate(['team_id' => $owner->currentTeam->id, 'title' => 'Clerk', 'description' => 'x', 'work_type' => 'full_time',
            'arrangement' => 'remote', 'pay_basis' => 'undisclosed', 'currency' => 'ZAR', 'openings' => 1, 'status' => 'published',
            'closes_on' => '2026-12-01']);

        $this->assertFalse($role->fresh()->isOpen(), 'it closed at the end of 1 December, business time');
        $this->assertFalse(Vacancy::query()->openToPublic()->withoutGlobalScopes()->whereKey($role->id)->exists());
    }
}
