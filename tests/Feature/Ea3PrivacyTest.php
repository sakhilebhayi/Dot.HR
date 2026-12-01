<?php

namespace Tests\Feature;

use App\Casts\SensitiveText;
use App\Models\Application;
use App\Models\ApplicationNote;
use App\Models\Employee;
use App\Models\HrCase;
use App\Models\ProfessionalProfile;
use App\Models\Team;
use App\Models\User;
use App\Models\Vacancy;
use App\Services\Hr\Cases;
use App\Services\Notify\ForwardNoticesToNotify;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsHrTeams;
use Tests\TestCase;

/**
 * EA-3 (enterprise readiness audit, POPIA and retention): regression tests for D-03, D-04, D-05 and E-06.
 */
class Ea3PrivacyTest extends TestCase
{
    use BuildsHrTeams;
    use RefreshDatabase;

    private function storedDocument(Employee $employee, string $path): void
    {
        Storage::disk('local')->put($path, 'encrypted bytes');
        DB::table('hr_documents')->insert([
            'team_id' => $employee->team_id, 'employee_id' => $employee->id, 'kind' => 'contract', 'title' => 'Contract',
            'file_name' => 'contract.pdf', 'mime' => 'application/pdf', 'size' => 15, 'path' => $path, 'sha256' => str_repeat('a', 64),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // ── D-05 ─────────────────────────────────────────────────────────────────

    public function test_recruiters_notes_are_encrypted_at_rest(): void
    {
        $owner = $this->owner();
        $vacancy = Vacancy::forceCreate(['team_id' => $owner->currentTeam->id, 'title' => 'Clerk', 'description' => 'x', 'work_type' => 'full_time',
            'arrangement' => 'remote', 'pay_basis' => 'undisclosed', 'currency' => 'ZAR', 'openings' => 1, 'status' => 'published']);
        $candidate = User::factory()->create();
        $application = Application::forceCreate(['team_id' => $vacancy->team_id, 'vacancy_id' => $vacancy->id, 'user_id' => $candidate->id, 'stage' => 'new']);

        $this->actingAs($owner);
        $note = (new ApplicationNote(['body' => 'Strong on Pastel; salary expectation R28k.']))->forceFill(['team_id' => $vacancy->team_id, 'application_id' => $application->id, 'author_id' => $owner->id]);
        $note->save();

        $raw = DB::table('application_notes')->where('id', $note->id)->value('body');
        $this->assertTrue(SensitiveText::looksEncrypted($raw));
        $this->assertStringNotContainsString('Pastel', $raw);
        $this->assertSame('Strong on Pastel; salary expectation R28k.', $note->fresh()->body);
    }

    // ── D-04: retention ──────────────────────────────────────────────────────

    public function test_the_purge_takes_files_with_rows_expires_ended_employment_and_respects_open_cases(): void
    {
        Storage::fake('local');
        $owner = $this->owner();
        $team = $owner->currentTeam;
        $days = (int) config('hr.retention_days');

        $removed = $this->employeeIn($team, null, ['first_name' => 'Removed']);
        $this->storedDocument($removed, 'hr-documents/'.$team->id.'/removed.enc');
        $removed->delete();
        DB::table('employees')->where('id', $removed->id)->update(['deleted_at' => now()->subDays($days + 1)]);

        $ended = $this->employeeIn($team, null, ['first_name' => 'Ended', 'status' => 'terminated', 'end_date' => now()->subDays($days + 5)->toDateString()]);
        $held = $this->employeeIn($team, null, ['first_name' => 'Held', 'status' => 'terminated', 'end_date' => now()->subDays($days + 5)->toDateString()]);
        $current = $this->employeeIn($team, null, ['first_name' => 'Current']);

        $this->actingAs($owner);
        app(Cases::class)->open($team, ['type' => 'disciplinary', 'category' => 'misconduct', 'employee_id' => $held->id, 'title' => 'T', 'summary' => 'S'], $owner);
        auth()->logout();

        $this->artisan('hr:purge-expired')->assertSuccessful();

        $exists = fn (Employee $e) => Employee::withoutTeamScope(fn () => Employee::withTrashed()->whereKey($e->id)->exists());
        $this->assertFalse($exists($removed));
        $this->assertFalse($exists($ended), 'employment ended longer ago than the retention period');
        $this->assertTrue($exists($held), 'held while a case about them is inside its own retention');
        $this->assertTrue($exists($current));
        Storage::disk('local')->assertMissing('hr-documents/'.$team->id.'/removed.enc');
        $this->assertSame(1, HrCase::withoutTeamScope(fn () => HrCase::query()->count()));
    }

    public function test_files_no_record_refers_to_are_swept_after_a_day(): void
    {
        Storage::fake('local');
        $owner = $this->owner();
        $person = $this->employeeIn($owner->currentTeam);
        $kept = 'hr-documents/'.$owner->currentTeam->id.'/kept.enc';
        $this->storedDocument($person, $kept);
        Storage::disk('local')->put('hr-documents/9/orphan.enc', 'x');
        Storage::disk('local')->put('hr-documents/9/fresh.enc', 'x');
        touch(Storage::disk('local')->path($kept), now()->subDays(3)->getTimestamp());
        touch(Storage::disk('local')->path('hr-documents/9/orphan.enc'), now()->subDays(3)->getTimestamp());

        $this->artisan('hr:sweep-files')->assertSuccessful();

        Storage::disk('local')->assertExists($kept);
        Storage::disk('local')->assertMissing('hr-documents/9/orphan.enc');
        Storage::disk('local')->assertExists('hr-documents/9/fresh.enc'); // an upload still in progress is left alone
    }

    public function test_audit_entries_keep_who_and_what_but_lose_the_ip_address_in_time(): void
    {
        $old = DB::table('hr_audit_log')->insertGetId(['action' => 'x.old', 'ip' => '203.0.113.9', 'created_at' => now()->subDays(400)]);
        $new = DB::table('hr_audit_log')->insertGetId(['action' => 'x.new', 'ip' => '203.0.113.9', 'created_at' => now()->subDays(10)]);

        $this->artisan('hr:retention')->assertSuccessful();

        $this->assertNull(DB::table('hr_audit_log')->where('id', $old)->value('ip'));
        $this->assertSame('x.old', DB::table('hr_audit_log')->where('id', $old)->value('action'));
        $this->assertSame('203.0.113.9', DB::table('hr_audit_log')->where('id', $new)->value('ip'));
    }

    // ── D-04: erasure ────────────────────────────────────────────────────────

    public function test_a_person_erases_their_own_account_and_employers_keep_their_records(): void
    {
        $owner = $this->owner();
        $person = $this->memberOf($owner, 'viewer');
        $record = $this->employeeIn($owner->currentTeam, $person);
        ProfessionalProfile::forceCreate(['user_id' => $person->id, 'visibility' => 'employers', 'handle' => 'erase12345']);
        $email = $person->email;

        $this->actingAs($person)->post(route('account.erase'), ['confirm_email' => 'wrong@example.test'])->assertSessionHasErrorsIn('eraseAccount', 'confirm_email');
        $this->assertSame($email, $person->fresh()->email);

        $this->actingAs($person)->post(route('account.erase'), ['confirm_email' => strtoupper($email)])->assertRedirect('/');

        $erased = $person->fresh();
        $this->assertSame('Erased person', $erased->name);
        $this->assertStringEndsWith('@erased.invalid', $erased->email);
        $this->assertNull($erased->infodot_user_uuid);
        $this->assertFalse(DB::table('professional_profiles')->where('user_id', $person->id)->exists());
        $this->assertFalse(DB::table('team_user')->where('user_id', $person->id)->exists());
        $this->assertNotNull($record->fresh(), 'the employer keeps the employment record');
        $this->assertNull($record->fresh()->user_id, '...unlinked from the erased account');
        $this->assertDatabaseHas('hr_audit_log', ['action' => 'person.erased', 'subject_id' => $person->id]);
    }

    public function test_an_owner_of_a_business_with_records_is_refused_until_it_is_handed_over(): void
    {
        $owner = $this->owner();
        $this->employeeIn($owner->currentTeam);

        $this->actingAs($owner)->post(route('account.erase'), ['confirm_email' => $owner->email])->assertSessionHasErrorsIn('eraseAccount', 'confirm_email');
        $this->assertNotSame('Erased person', $owner->fresh()->name);
        $this->assertNotNull(Team::find($owner->currentTeam->id));
    }

    public function test_an_operator_erases_on_request_by_email(): void
    {
        $person = User::factory()->withPersonalTeam()->create(['email' => 'ask@example.test']);

        $this->artisan('hr:erase-person', ['email' => 'ASK@example.test', '--force' => true])->assertSuccessful();

        $this->assertSame('Erased person', $person->fresh()->name);
        $this->assertNull(Team::find($person->personalTeam()?->id ?? 0));
    }

    // ── D-03 / E-06 ──────────────────────────────────────────────────────────

    public function test_ready_says_when_retention_is_paused(): void
    {
        config(['dot_cron.essential_only' => true]);
        $this->getJson('/ready')->assertJsonPath('checks.retention.paused', true);

        config(['dot_cron.essential_only' => false]);
        $this->getJson('/ready')->assertJsonPath('checks.retention.paused', false);
    }

    public function test_emails_about_cases_plans_and_leaving_carry_a_neutral_title(): void
    {
        $this->assertSame('You have an update in Dot.HR', ForwardNoticesToNotify::emailTitle('A new grievance was lodged', 'https://hr.test/cases/5'));
        $this->assertSame('You have an update in Dot.HR', ForwardNoticesToNotify::emailTitle('HR received your resignation', 'https://hr.test/my-work/resignation'));
        $this->assertSame('You have an update in Dot.HR', ForwardNoticesToNotify::emailTitle('Your plan was stopped', 'https://hr.test/my-work/plans/3'));
        $this->assertSame('Training booked for you', ForwardNoticesToNotify::emailTitle('Training booked for you', 'https://hr.test/my-work/learning'));
    }
}
