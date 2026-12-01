<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Services\Hr\Audit;
use App\Services\Hr\EncryptedFiles;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Retention: permanently removes employees and leave requests that were soft-deleted more
 * than config('hr.retention_days') days ago. An expired employee takes their leave history
 * with them. Every purged row writes an audit entry (action employee.purged / leave.purged,
 * subject id only, no actor, no personal data). Audit rows themselves are never purged.
 *
 * EA-3 (D-04):
 *  - a terminated employee whose employment ended more than retention_days ago expires too, removed or not
 *    (BCEA s31 keeps records three years after employment ends; POPIA s14 not longer than needed);
 *  - an employee who is still the subject of a case inside its own retention period (case_retention_days after it
 *    closed, or still open) is held back until that case expires, because removing the employee removes the case;
 *  - the encrypted files of the employee's documents and contractor invoices are deleted with the rows, so nothing
 *    personal is left on disk (hr:sweep-files removes any file no row refers to).
 *
 * Runs with no signed-in user and across every team, so it opts out of HasTeamScope
 * explicitly, and records no actor even if run from a logged-in context.
 */
class PurgeExpiredHrRecords extends Command
{
    protected $signature = 'hr:purge-expired {--dry-run : Report what would be purged without deleting anything}';

    protected $description = 'Permanently delete soft-deleted employees and leave requests older than the retention period';

    private const BATCH = 200;

    public function handle(): int
    {
        $days = (int) config('hr.retention_days');

        if ($days < 1) {
            $this->error('hr.retention_days must be at least 1; refusing to purge.');

            return self::FAILURE;
        }

        $cutoff = now()->subDays($days);
        $dry = (bool) $this->option('dry-run');

        [$employees, $leave] = Employee::withoutTeamScope(fn () => Audit::asSystem(
            fn () => $dry ? $this->count($cutoff) : $this->purge($cutoff)
        ));

        $this->info(sprintf(
            '%s %d employee record(s) and %d leave request(s) soft-deleted before %s (retention %d days).',
            $dry ? 'Would purge' : 'Purged',
            $employees,
            $leave,
            $cutoff->toDateTimeString(),
            $days,
        ));

        return self::SUCCESS;
    }

    /**
     * Employees past retention: removed before the cutoff, or terminated with employment ended before it; never one still held by a case.
     *
     * @return Builder<Employee>
     */
    private function expired($cutoff): Builder
    {
        $caseCutoff = now()->subDays(max(30, (int) config('hr.case_retention_days')));

        return Employee::withTrashed()
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->whereNotNull('deleted_at')->where('deleted_at', '<=', $cutoff))
                ->orWhere(fn ($q) => $q->where('status', 'terminated')->whereNotNull('end_date')->whereDate('end_date', '<=', $cutoff->toDateString())))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('hr_cases')->whereColumn('hr_cases.employee_id', 'employees.id')
                ->where(fn ($q) => $q->whereNull('hr_cases.closed_at')->orWhere('hr_cases.closed_at', '>', $caseCutoff)));
    }

    /**
     * The stored files of this person's documents and contractor invoices (the rows go with the employee).
     *
     * @return list<string>
     */
    private function filePaths(Employee $employee): array
    {
        return DB::table('hr_documents')->where('employee_id', $employee->id)->pluck('path')
            ->merge(DB::table('contractor_invoices')->whereIn('engagement_id', DB::table('engagements')->where('employee_id', $employee->id)->select('id'))
                ->whereNotNull('file_path')->pluck('file_path'))
            ->filter()->map(fn ($path) => (string) $path)->values()->all();
    }

    /** @return array{0: int, 1: int} */
    private function count($cutoff): array
    {
        $expired = $this->expired($cutoff);

        $leave = LeaveRequest::withTrashed()
            ->where(fn ($q) => $q
                ->whereIn('employee_id', (clone $expired)->select('id'))
                ->orWhere(fn ($q) => $q->whereNotNull('deleted_at')->where('deleted_at', '<=', $cutoff)))
            ->count();

        return [(clone $expired)->count(), $leave];
    }

    /** @return array{0: int, 1: int} */
    private function purge($cutoff): array
    {
        $employees = 0;
        $leave = 0;

        // An expired employee goes with their whole leave history.
        do {
            $batch = $this->expired($cutoff)->orderBy('id')->limit(self::BATCH)->get();

            foreach ($batch as $employee) {
                // EA-9 (N-3): the person's rows go in one transaction; their stored files are deleted only once that has
                // committed, so a failed delete never leaves records pointing at files that are gone.
                $paths = $this->filePaths($employee);

                $leave += DB::transaction(function () use ($employee): int {
                    $removed = 0;
                    LeaveRequest::withTrashed()->where('employee_id', $employee->id)->get()->each(function (LeaveRequest $request) use (&$removed): void {
                        $request->forceDelete();
                        $removed++;
                    });
                    $employee->forceDelete();

                    return $removed;
                });

                $files = app(EncryptedFiles::class);
                foreach ($paths as $path) {
                    $files->delete($path);
                }
                $employees++;
            }
        } while ($batch->count() === self::BATCH);

        // Individually expired leave requests of employees who remain.
        do {
            $batch = LeaveRequest::onlyTrashed()->where('deleted_at', '<=', $cutoff)->orderBy('id')->limit(self::BATCH)->get();

            foreach ($batch as $request) {
                $request->forceDelete();
                $leave++;
            }
        } while ($batch->count() === self::BATCH);

        return [$employees, $leave];
    }
}
