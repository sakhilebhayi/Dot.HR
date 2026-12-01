<?php

namespace App\Http\Controllers;

use App\Console\Commands\SchedulerHeartbeat;
use App\Support\EssentialCron;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Readiness for uptime monitors and Dot.Guardian (R-32 Phase 8). /up only says PHP answers;
 * /ready says Dot.HR can do its job: the database answers and has no pending migrations, the
 * cache reads back what it wrote, storage is writable, and the scheduler ran recently.
 * 200 when every check passes, 503 otherwise. It names checks and ages — never a host,
 * a credential, an error message or a count of anyone's data.
 */
class ReadyController extends Controller
{
    /** The scheduler beats every five minutes; three missed beats is a failure. */
    public const STALE_AFTER_SECONDS = 900;

    public function __invoke(Migrator $migrator): JsonResponse
    {
        $checks = [
            'database' => $this->attempt(function () use ($migrator) {
                DB::select('select 1');
                $files = array_keys($migrator->getMigrationFiles(database_path('migrations')));
                $pending = array_diff($files, $migrator->getRepository()->getRan());

                return ['ok' => $pending === [], 'pending_migrations' => count($pending)];
            }),
            'cache' => $this->attempt(function () {
                $key = 'hr:ready:'.Str::random(8);
                Cache::put($key, 'yes', 30);
                $ok = Cache::pull($key) === 'yes';

                return ['ok' => $ok];
            }),
            'storage' => ['ok' => is_writable(storage_path('framework/cache')) && is_writable(storage_path('logs'))],
            'scheduler' => $this->scheduler(),
            // EA-3 (D-03): says plainly when the owner's essential-only cron order has paused retention (hr:purge-expired,
            // hr:retention, hr:sweep-files). Information, not a failure: the order is deliberate.
            'retention' => ['ok' => true, 'paused' => self::retentionPaused()],
            'queue' => $this->attempt(fn () => $this->queue()),
        ];

        $ok = collect($checks)->every(fn (array $check) => $check['ok']);

        return response()
            ->json(['status' => $ok ? 'ok' : 'fail', 'checks' => $checks, 'checked_at' => now()->toIso8601String()], $ok ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }

    /** Jobs not picked up for this long mean the worker has stopped (it runs every two minutes). */
    public const QUEUE_STALE_AFTER_SECONDS = 1800;

    /**
     * EA-4 (C-02): is queued work (Dot.Notify emails, analytics) being delivered? Fails when the oldest waiting job is older
     * than half an hour. Counts of jobs only; a job's contents are never read.
     *
     * @return array{ok: bool, waiting: int, oldest_seconds: int|null, failed: int}
     */
    private function queue(): array
    {
        if (config('queue.default') !== 'database') {
            return ['ok' => true, 'waiting' => 0, 'oldest_seconds' => null, 'failed' => 0];
        }

        $oldest = DB::table('jobs')->whereNull('reserved_at')->min('created_at');
        $age = $oldest === null ? null : max(0, now()->getTimestamp() - (int) $oldest);

        return [
            'ok' => $age === null || $age < self::QUEUE_STALE_AFTER_SECONDS,
            'waiting' => DB::table('jobs')->count(),
            'oldest_seconds' => $age,
            'failed' => DB::table('failed_jobs')->count(),
        ];
    }

    public static function retentionPaused(): bool
    {
        if (! config('dot_cron.essential_only')) {
            return false;
        }

        $needles = EssentialCron::needles();

        return collect(['hr:purge-expired', 'hr:retention'])->contains(fn (string $job) => ! collect($needles)->contains(fn (string $n) => str_contains($job, $n)));
    }

    /** @return array{ok: bool, last_run_seconds_ago: int|null} */
    private function scheduler(): array
    {
        $last = Cache::get(SchedulerHeartbeat::KEY);

        if (! is_int($last)) {
            // Nothing recorded yet (a fresh deploy or a cleared cache): unknown, not failed.
            return ['ok' => true, 'last_run_seconds_ago' => null];
        }

        $age = max(0, now()->getTimestamp() - $last);

        return ['ok' => $age <= self::STALE_AFTER_SECONDS, 'last_run_seconds_ago' => $age];
    }

    /**
     * @param  callable(): array<string, mixed>  $check
     * @return array<string, mixed>
     */
    private function attempt(callable $check): array
    {
        try {
            return $check();
        } catch (Throwable) {
            return ['ok' => false];
        }
    }
}
