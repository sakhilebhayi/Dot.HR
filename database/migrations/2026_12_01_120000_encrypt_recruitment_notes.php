<?php

use App\Casts\SensitiveText;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * EA-3 (D-05): encrypts recruiters' notes, interview feedback, notes to candidates and offer terms already stored as
 * plaintext (the SensitiveText cast reads both, so nothing breaks before or during this). Idempotent: encrypted values are
 * left alone. Down leaves the data encrypted (it stays readable through the cast).
 */
return new class extends Migration
{
    private const FIELDS = [
        'application_notes' => ['body'],
        'interviews' => ['feedback', 'candidate_note'],
        'offers' => ['terms'],
    ];

    public function up(): void
    {
        foreach (self::FIELDS as $table => $columns) {
            DB::table($table)->select(['id', ...$columns])->orderBy('id')->chunkById(200, function ($rows) use ($table, $columns) {
                foreach ($rows as $row) {
                    $changes = [];
                    foreach ($columns as $column) {
                        $value = $row->{$column};
                        if ($value !== null && ! SensitiveText::looksEncrypted((string) $value)) {
                            $changes[$column] = Crypt::encryptString((string) $value);
                        }
                    }
                    if ($changes !== []) {
                        DB::table($table)->where('id', $row->id)->update($changes);
                    }
                }
            });
        }
    }

    public function down(): void
    {
        // Encrypted values stay readable through SensitiveText; nothing to undo.
    }
};
