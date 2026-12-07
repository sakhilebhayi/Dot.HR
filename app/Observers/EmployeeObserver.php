<?php

namespace App\Observers;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Services\Hr\Audit;

/**
 * Audit trail for employee records, on every code path (controller, console, factory),
 * so nothing can change a record without a trace. Never logs values of personal fields.
 */
class EmployeeObserver
{
    public function created(Employee $employee): void
    {
        $fields = collect($employee->getAttributes())
            ->filter(fn ($v, $k) => $v !== null && ! in_array($k, ['id', 'team_id', 'created_at', 'updated_at', 'deleted_at', 'email_hash', 'infodot_user_uuid', 'created_by'], true))
            ->keys()->values()->all();

        Audit::record('employee.created', $employee, $fields);
    }

    public function updated(Employee $employee): void
    {
        $fields = Audit::changedFields($employee);

        if ($fields === []) {
            return;
        }

        $changes = Audit::diff($employee, $fields, Employee::AUDIT_FIELDS);

        $action = 'employee.updated';

        if ($fields === ['user_id']) {
            $action = $employee->user_id === null ? 'employee.unlinked' : 'employee.linked';
        }

        Audit::record($action, $employee, $fields, $changes);
    }

    public function deleted(Employee $employee): void
    {
        if ($employee->isForceDeleting()) {
            return;
        }

        Audit::record('employee.deleted', $employee);

        // EA-2 (F-03): a removed person's pending leave can no longer be decided (they leave HR's lists), so it is cancelled
        // now, on the audit trail, instead of waiting forever and blocking payroll sign-off. Approved leave is history and stays.
        LeaveRequest::query()->where('employee_id', $employee->id)->where('status', LeaveRequest::STATUS_PENDING)->get()
            ->each(function (LeaveRequest $request) {
                // EA-9 (N-5): saved quietly so the leave observer does not write a second, generic audit entry.
                $request->forceFill(['status' => LeaveRequest::STATUS_CANCELLED])->saveQuietly();
                Audit::record('leave.cancelled_on_removal', $request, ['status'], ['status' => ['from' => LeaveRequest::STATUS_PENDING, 'to' => LeaveRequest::STATUS_CANCELLED]]);
            });
    }

    public function restored(Employee $employee): void
    {
        Audit::record('employee.restored', $employee);
    }

    public function forceDeleted(Employee $employee): void
    {
        Audit::record('employee.purged', $employee);
    }
}
