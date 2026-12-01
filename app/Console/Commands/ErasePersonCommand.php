<?php

namespace App\Console\Commands;

use App\Actions\Privacy\ErasePerson;
use App\Models\User;
use App\Services\Hr\Audit;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * EA-3 (D-04): an operator carries out a person's erasure request (POPIA s24) received by email or post. Shows what will
 * happen and asks before doing it. See App\Actions\Privacy\ErasePerson for what is erased and what is kept.
 */
class ErasePersonCommand extends Command
{
    protected $signature = 'hr:erase-person {email : The account\'s email address} {--force : Do not ask for confirmation}';

    protected $description = 'Erase a person\'s Dot.HR account at their request (employment records an employer must keep are unlinked, not erased)';

    public function handle(ErasePerson $erase): int
    {
        $user = User::query()->whereRaw('lower(email) = ?', [mb_strtolower(trim((string) $this->argument('email')))])->first();

        if ($user === null) {
            $this->error('No account has that email address.');

            return self::FAILURE;
        }

        $this->line('Account #'.$user->id.': its name, address, InfoDot link, career profile, applications, memberships and sign-ins will be erased.');
        $this->line('Employment records employers hold are unlinked and kept for their retention period.');

        if (! $this->option('force') && ! $this->confirm('Erase this account?')) {
            return self::FAILURE;
        }

        try {
            Audit::asSystem(fn () => $erase($user));
        } catch (ValidationException $e) {
            $this->error(collect($e->errors())->flatten()->first());

            return self::FAILURE;
        }

        $this->info('Erased.');

        return self::SUCCESS;
    }
}
