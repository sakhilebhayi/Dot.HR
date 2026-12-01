<?php

namespace App\Console\Commands;

use App\Services\Hr\Audit;
use App\Services\Hr\EncryptedFiles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * EA-3 (D-04, POPIA s14): removes encrypted uploads (employment documents, contractor invoices) that no record refers to
 * any more: left behind by a database cascade, a purge before EA-3, or an upload whose record was never saved. Only files
 * older than a day are touched, so an upload in progress is never removed. One audit entry with the count, no paths.
 */
class SweepOrphanFiles extends Command
{
    protected $signature = 'hr:sweep-files {--dry-run : Report what would be removed without removing it}';

    protected $description = 'Remove stored HR files that no document or invoice refers to';

    public function handle(EncryptedFiles $files): int
    {
        $referenced = DB::table('hr_documents')->pluck('path')
            ->merge(DB::table('contractor_invoices')->whereNotNull('file_path')->pluck('file_path'))
            ->filter()->flip();

        $dayAgo = now()->subDay()->getTimestamp();
        $disk = Storage::disk('local');

        $orphans = collect($files->all())
            ->reject(fn (string $path) => $referenced->has($path))
            ->filter(fn (string $path) => $disk->lastModified($path) < $dayAgo)
            ->values();

        $dry = (bool) $this->option('dry-run');

        if (! $dry) {
            $orphans->each(fn (string $path) => $files->delete($path));

            if ($orphans->isNotEmpty()) {
                Audit::asSystem(fn () => Audit::record('retention.files_swept', null, [], ['removed' => $orphans->count()]));
            }
        }

        $this->info(sprintf('%s %d stored file(s) no record refers to.', $dry ? 'Would remove' : 'Removed', $orphans->count()));

        return self::SUCCESS;
    }
}
