<?php

namespace App\Services\InfoDot;

use App\Models\Application;
use App\Models\Employee;
use App\Models\EmployeeCertification;
use App\Models\LeaveRequest;
use App\Models\LifecycleChecklist;
use App\Models\LifecycleTask;
use App\Models\Team;
use App\Models\User;
use App\Models\Vacancy;
use App\Support\Hr\HrAccess;
use App\Support\Hr\LocalTime;
use Dot\Connect\Contracts\SummaryProvider;
use Dot\Connect\Jwt\Pass;

/**
 * GET /api/connect/v1/summary in Dot.HR (R-81): counts of a business's people work, so Dot.Brains can say "two leave
 * requests are waiting" without reading one. Totals only: no name, no date, no reason, nothing about any one person.
 * Only for the people HR lets see the whole team (the business owner, an admin, a manager), the same line as the
 * employee list: an employee with only their own record gets nothing, as does a platform acting as itself.
 */
class HrSummary implements SummaryProvider
{
    public function summary(string $companyUuid, Pass $pass): ?array
    {
        if (! $pass->isForPerson() || $pass->companyUuid !== $companyUuid) {
            return null;
        }

        $team = Team::where('infodot_team_uuid', $companyUuid)->first();
        $person = User::where('infodot_user_uuid', $pass->personUuid)->first();
        $access = $team === null || $person === null ? null : HrAccess::forTeamId($person, $team->id);

        if ($team === null || $access === null || ! ($access->isAdmin() || $access->isManager())) {
            return null;
        }

        return Employee::withoutTeamScope(function () use ($team): array {
            $today = LocalTime::today()->toDateString();
            $staff = fn () => Employee::query()->where('employees.team_id', $team->id)->where('employees.status', '!=', 'terminated');
            $leave = fn () => LeaveRequest::query()->where('leave_requests.team_id', $team->id)->whereIn('leave_requests.employee_id', $staff()->select('employees.id'));

            return [
                'employees' => $staff()->count(),
                'employees_on_leave_today' => $leave()->where('status', 'approved')->whereDate('start_date', '<=', $today)->whereDate('end_date', '>=', $today)->distinct()->count('employee_id'),
                'leave_requests_waiting_for_a_decision' => $leave()->where('status', 'pending')->count(),
                'approved_leave_starting_in_the_next_14_days' => $leave()->where('status', 'approved')->whereDate('start_date', '>', $today)->whereDate('start_date', '<=', LocalTime::today()->addDays(14)->toDateString())->count(),
                'vacancies_open_for_applications' => Vacancy::query()->where('team_id', $team->id)->where('status', 'published')->count(),
                'applications_in_progress' => Application::query()->where('team_id', $team->id)->whereIn('stage', Application::OPEN_STAGES)->count(),
                'certifications_expired' => EmployeeCertification::query()->where('team_id', $team->id)->whereIn('employee_id', $staff()->select('employees.id'))->whereNotNull('expires_on')->whereDate('expires_on', '<', $today)->count(),
                'certifications_expiring_in_the_next_60_days' => EmployeeCertification::query()->where('team_id', $team->id)->whereIn('employee_id', $staff()->select('employees.id'))->whereDate('expires_on', '>=', $today)->whereDate('expires_on', '<=', LocalTime::today()->addDays(60)->toDateString())->count(),
                'onboarding_and_leaving_tasks_open' => LifecycleTask::query()->where('team_id', $team->id)->whereNull('completed_at')
                    ->whereIn('lifecycle_checklist_id', LifecycleChecklist::query()->where('team_id', $team->id)->where('status', 'open')->select('id'))->count(),
            ];
        });
    }
}
