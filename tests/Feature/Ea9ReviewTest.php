<?php

namespace Tests\Feature;

use App\Models\Timesheet;
use App\Services\Hr\PayrollInputs;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsHrTeams;
use Tests\TestCase;

/**
 * EA-9 (independent re-score findings): N-1 and the remaining F-10 places.
 */
class Ea9ReviewTest extends TestCase
{
    use BuildsHrTeams;
    use RefreshDatabase;

    public function test_a_person_removed_mid_period_keeps_their_hours_in_that_periods_payroll(): void
    {
        $owner = $this->owner();
        $person = $this->employeeIn($owner->currentTeam, null, ['employment_type' => 'full_time']);
        $week = CarbonImmutable::now()->startOfMonth()->startOfWeek();
        (new Timesheet)->forceFill(['team_id' => $owner->currentTeam->id, 'employee_id' => $person->id, 'week_start' => $week->toDateString(),
            'status' => 'approved', 'worked_minutes' => 2400, 'overtime_minutes' => 0, 'submitted_at' => now()])->save();

        $this->actingAs($owner);
        $person->delete();

        $rows = collect(app(PayrollInputs::class)->rows(CarbonImmutable::now()->startOfMonth()->startOfWeek(), CarbonImmutable::now()->endOfMonth()));
        $this->assertSame(2400, $rows->firstWhere('employee.id', $person->id)['worked'] ?? null);

        // Someone removed before the period is not in it.
        $this->travel(2)->months();
        $later = collect(app(PayrollInputs::class)->rows(CarbonImmutable::now()->startOfMonth(), CarbonImmutable::now()->endOfMonth()));
        $this->assertNull($later->firstWhere('employee.id', $person->id));
    }
}
