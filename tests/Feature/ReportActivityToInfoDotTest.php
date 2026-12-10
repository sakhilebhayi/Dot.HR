<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeCertification;
use App\Models\LeaveRequest;
use App\Models\LifecycleChecklist;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Business workspace W4: each company linked to InfoDot gets one complete report of its waiting HR work (undecided leave, checklists due
 * or overdue, certifications expired or expiring soon), all for its owners and admins, and nothing from another company.
 */
class ReportActivityToInfoDotTest extends TestCase
{
    use RefreshDatabase;

    private const HUB = 'https://hub.test';

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    /** @var list<array<string, mixed>> */
    private array $reports = [];

    private bool $hubDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'hr', 'dotconnect.hub' => self::HUB, 'dotconnect.secret' => Str::random(40)]);
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(10, 0));

        Http::fake([self::HUB.'/api/connect/v1/activity' => function (Request $request) {
            if ($this->hubDown) {
                return Http::response(null, 500);
            }
            $this->reports[] = $request->data() + ['_platform' => $request->header('X-Dot-Platform')[0] ?? null];

            return Http::response(['saved' => count($request['items'])]);
        }]);
    }

    private function company(?string $uuid = self::COMPANY): Team
    {
        $team = Team::factory()->create(['personal_team' => false]);
        $team->forceFill(['infodot_team_uuid' => $uuid])->save();

        return $team;
    }

    private function employee(Team $team, string $first, string $last): Employee
    {
        return Employee::withoutTeamScope(fn () => Employee::factory()->create(['team_id' => $team->id, 'first_name' => $first, 'last_name' => $last]));
    }

    private function checklist(Employee $employee, string $process, ?string $due, string $status = 'open'): LifecycleChecklist
    {
        $checklist = new LifecycleChecklist;
        $checklist->forceFill(['team_id' => $employee->team_id, 'employee_id' => $employee->id, 'process' => $process, 'status' => $status, 'due_on' => $due])->save();

        return $checklist;
    }

    private function certification(Employee $employee, string $name, string $expires): void
    {
        $cert = new EmployeeCertification(['name' => $name, 'issuer' => 'SAQA', 'issued_on' => '2024-01-01', 'expires_on' => $expires]);
        $cert->forceFill(['team_id' => $employee->team_id, 'employee_id' => $employee->id])->save();
    }

    public function test_waiting_hr_work_is_reported_to_owners_and_admins(): void
    {
        $team = $this->company();
        $thandi = $this->employee($team, 'Thandi', 'Nkosi');
        $sipho = $this->employee($team, 'Sipho', 'Dlamini');

        LeaveRequest::withoutTeamScope(fn () => LeaveRequest::factory()->create(['team_id' => $team->id, 'employee_id' => $thandi->id, 'start_date' => '2026-12-22', 'end_date' => '2026-12-24']));
        LeaveRequest::withoutTeamScope(fn () => LeaveRequest::factory()->create(['team_id' => $team->id, 'employee_id' => $sipho->id, 'status' => 'approved']));
        $this->checklist($sipho, 'onboarding', '2026-12-08');
        $this->checklist($thandi, 'offboarding', '2026-12-10');
        $this->checklist($thandi, 'onboarding', '2026-12-01', 'done');
        $this->checklist($sipho, 'offboarding', '2026-12-30');
        $this->certification($thandi, 'First aid', '2026-12-01');
        $this->certification($sipho, 'Forklift licence', '2026-12-31');
        $this->certification($sipho, 'Driving licence', '2027-06-30');

        $this->artisan('hr:report-activity')->assertSuccessful();

        $this->assertCount(1, $this->reports);
        $report = $this->reports[0];
        $this->assertSame([self::COMPANY, true, 'hr'], [$report['company'], $report['complete'], $report['_platform']]);

        $items = collect($report['items'])->keyBy('title');
        $this->assertSame([
            'Leave for Thandi Nkosi, 22 Dec to 24 Dec',
            'Onboarding for Sipho Dlamini',
            'Offboarding for Thandi Nkosi',
            'First aid for Thandi Nkosi',
            'Forklift licence for Sipho Dlamini',
        ], $items->keys()->all());
        $this->assertSame(['Waiting for a decision', 'high'], [$items['Leave for Thandi Nkosi, 22 Dec to 24 Dec']['what'], $items['Leave for Thandi Nkosi, 22 Dec to 24 Dec']['priority']]);
        $this->assertSame('Overdue since 8 Dec', $items['Onboarding for Sipho Dlamini']['what']);
        $this->assertSame(['Due today', 'normal'], [$items['Offboarding for Thandi Nkosi']['what'], $items['Offboarding for Thandi Nkosi']['priority']]);
        $this->assertSame(['Expired on 1 Dec 2026', 'high'], [$items['First aid for Thandi Nkosi']['what'], $items['First aid for Thandi Nkosi']['priority']]);
        $this->assertSame('Expires on 31 Dec 2026', $items['Forklift licence for Sipho Dlamini']['what']);
        $this->assertSame(['approvers'], $items->pluck('audience')->unique()->values()->all());
        $this->assertTrue($items->every(fn (array $i) => ! isset($i['person'])));
    }

    public function test_each_company_gets_only_its_own_work_and_unlinked_teams_are_left_out(): void
    {
        $acme = $this->company();
        $other = $this->company('22222222-2222-4222-8222-222222222222');
        $this->checklist($this->employee($other, 'Lerato', 'Mokoena'), 'onboarding', '2026-12-09');
        $this->checklist($this->employee($this->company(null), 'Hidden', 'Person'), 'onboarding', '2026-12-09');

        $this->artisan('hr:report-activity')->assertSuccessful();

        $this->assertCount(2, $this->reports);
        $byCompany = collect($this->reports)->keyBy('company');
        $this->assertSame([], $byCompany[$acme->infodot_team_uuid]['items']);
        $this->assertSame(['Onboarding for Lerato Mokoena'], array_column($byCompany['22222222-2222-4222-8222-222222222222']['items'], 'title'));
    }

    public function test_nothing_is_sent_while_connect_is_off_and_an_unreachable_hub_does_not_fail_the_run(): void
    {
        $this->company();
        config(['dotconnect.enabled' => false]);
        $this->artisan('hr:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports);

        config(['dotconnect.enabled' => true]);
        $this->hubDown = true;
        $this->artisan('hr:report-activity')->expectsOutputToContain('1 not reached')->assertSuccessful();
    }

    public function test_each_report_carries_figures_kinds_dates_and_who_is_on_leave(): void
    {
        $team = $this->company();
        $thandi = $this->employee($team, 'Thandi', 'Nkosi');
        $sipho = $this->employee($team, 'Sipho', 'Dlamini');
        $lerato = $this->employee($team, 'Lerato', 'Mokoena');
        $thandi->forceFill(['infodot_user_uuid' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'])->saveQuietly();

        LeaveRequest::withoutTeamScope(fn () => LeaveRequest::factory()->create(['team_id' => $team->id, 'employee_id' => $thandi->id, 'status' => 'approved', 'start_date' => '2026-12-08', 'end_date' => '2026-12-14']));
        LeaveRequest::withoutTeamScope(fn () => LeaveRequest::factory()->create(['team_id' => $team->id, 'employee_id' => $sipho->id, 'status' => 'approved', 'start_date' => '2026-12-09', 'end_date' => '2026-12-11']));
        LeaveRequest::withoutTeamScope(fn () => LeaveRequest::factory()->create(['team_id' => $team->id, 'employee_id' => $lerato->id, 'status' => 'approved', 'start_date' => '2026-12-20', 'end_date' => '2026-12-22']));
        LeaveRequest::withoutTeamScope(fn () => LeaveRequest::factory()->create(['team_id' => $team->id, 'employee_id' => $lerato->id, 'start_date' => '2026-12-28', 'end_date' => '2026-12-29']));
        $this->checklist($sipho, 'onboarding', '2026-12-08');
        $this->certification($lerato, 'Forklift licence', '2026-12-31');

        $this->artisan('hr:report-activity')->assertSuccessful();
        $report = $this->reports[0];

        // Only staff linked to an InfoDot account are named; Sipho is on leave but has no InfoDot account.
        $this->assertSame([['person' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'until' => '2026-12-14']], $report['away']);

        $figures = collect($report['summary'])->mapWithKeys(fn ($f) => [$f['label'] => [$f['count'], $f['audience']]])->all();
        $this->assertSame(['People' => [3, 'approvers'], 'On leave today' => [2, 'approvers'], 'Leave waiting' => [1, 'approvers'], 'Certificates to renew' => [1, 'approvers']], $figures);

        $items = collect($report['items'])->keyBy('title');
        $this->assertSame(['approval', '2026-12-28'], [$items['Leave for Lerato Mokoena, 28 Dec to 29 Dec']['kind'], $items['Leave for Lerato Mokoena, 28 Dec to 29 Dec']['due']]);
        $this->assertSame(['overdue', '2026-12-08'], [$items['Onboarding for Sipho Dlamini']['kind'], $items['Onboarding for Sipho Dlamini']['due']]);
        $this->assertSame(['due_soon', '2026-12-31'], [$items['Forklift licence for Lerato Mokoena']['kind'], $items['Forklift licence for Lerato Mokoena']['due']]);
    }
}
