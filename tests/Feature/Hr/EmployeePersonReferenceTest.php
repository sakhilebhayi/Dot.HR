<?php

namespace Tests\Feature\Hr;

use App\Models\Employee;
use App\Models\HrAuditLog;
use App\Sso\HrProvisioner;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsHrTeams;
use Tests\TestCase;

/**
 * R-81: an employee record carries the InfoDot person reference of the account it is linked to. It follows the link on
 * every path, is never set by hand, and appears in no array form of the record and in no audit entry.
 */
class EmployeePersonReferenceTest extends TestCase
{
    use BuildsHrTeams;
    use RefreshDatabase;

    private const PERSON = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private function reference(Employee $employee): ?string
    {
        return Employee::withoutTeamScope(fn () => Employee::withTrashed()->whereKey($employee->id)->value('infodot_user_uuid'));
    }

    /** @return list<string> every field name the audit log holds for the record */
    private function auditedFields(Employee $employee): array
    {
        return HrAuditLog::withoutTeamScope(fn () => HrAuditLog::query()->where('subject_type', Employee::class)->where('subject_id', $employee->id)->get())
            ->flatMap(fn (HrAuditLog $row) => array_merge((array) $row->fields, array_keys((array) $row->changes)))->unique()->values()->all();
    }

    public function test_a_record_created_with_a_linked_account_carries_that_accounts_reference(): void
    {
        $owner = $this->owner();
        $member = $this->memberOf($owner, 'viewer');
        $member->forceFill(['infodot_user_uuid' => self::PERSON])->save();

        $linked = $this->employeeIn($owner->currentTeam, $member);
        $unlinked = $this->employeeIn($owner->currentTeam, null, ['email' => 'nobody@example.test']);

        $this->assertSame(self::PERSON, $this->reference($linked));
        $this->assertNull($this->reference($unlinked));
        $this->assertNotContains('infodot_user_uuid', $this->auditedFields($linked));
    }

    public function test_linking_sets_the_reference_and_unlinking_clears_it_and_the_audit_log_reads_as_before(): void
    {
        $owner = $this->owner();
        $member = $this->memberOf($owner, 'viewer');
        $member->forceFill(['infodot_user_uuid' => self::PERSON])->save();
        $employee = $this->employeeIn($owner->currentTeam, null, ['email' => 'nobody@example.test']);

        $this->actingAs($owner)->post(route('employees.link', $employee), ['user_id' => $member->id])->assertRedirect();
        $this->assertSame(self::PERSON, $this->reference($employee));

        $this->actingAs($owner)->delete(route('employees.unlink', $employee))->assertRedirect();
        $this->assertNull($this->reference($employee));

        $actions = HrAuditLog::withoutTeamScope(fn () => HrAuditLog::query()->where('subject_type', Employee::class)->where('subject_id', $employee->id)->orderBy('id')->pluck('action')->all());
        $this->assertSame(['employee.created', 'employee.linked', 'employee.unlinked'], $actions);
        $this->assertNotContains('infodot_user_uuid', $this->auditedFields($employee));
    }

    public function test_a_link_to_an_account_infodot_does_not_know_carries_no_reference(): void
    {
        $owner = $this->owner();
        $member = $this->memberOf($owner, 'viewer');

        $this->assertNull($this->reference($this->employeeIn($owner->currentTeam, $member)));
    }

    public function test_linking_by_verified_email_at_sign_in_sets_the_reference(): void
    {
        $owner = $this->owner();
        $member = $this->memberOf($owner, 'viewer');
        $member->forceFill(['infodot_user_uuid' => self::PERSON])->save();
        $employee = $this->employeeIn($owner->currentTeam, null, ['email' => $member->email]);

        event(new Login('web', $member, false));

        $this->assertSame($member->id, $employee->fresh()->user_id);
        $this->assertSame(self::PERSON, $this->reference($employee));
    }

    public function test_records_follow_when_their_account_is_linked_to_infodot_later_or_the_link_is_dropped(): void
    {
        $owner = $this->owner();
        $member = $this->memberOf($owner, 'viewer');
        $employee = $this->employeeIn($owner->currentTeam, $member);
        $someoneElse = $this->employeeIn($owner->currentTeam, null, ['email' => 'other@example.test']);
        $entries = HrAuditLog::withoutTeamScope(fn () => HrAuditLog::query()->count());

        app(HrProvisioner::class)->link($member, self::PERSON);

        $this->assertSame(self::PERSON, $this->reference($employee));
        $this->assertNull($this->reference($someoneElse));
        $this->assertSame($entries, HrAuditLog::withoutTeamScope(fn () => HrAuditLog::query()->count()), 'a derived value adds nothing to the audit log');

        $member->forceFill(['infodot_user_uuid' => null])->save();
        $this->assertNull($this->reference($employee));
    }

    public function test_the_reference_cannot_be_set_by_a_form_and_is_in_no_array_form_of_the_record(): void
    {
        $owner = $this->owner();
        $employee = $this->employeeIn($owner->currentTeam, null, ['email' => 'nobody@example.test', 'infodot_user_uuid' => 'made-up']);

        $this->assertNull($this->reference($employee));
        $this->assertFalse($employee->isFillable('infodot_user_uuid'));

        $member = $this->memberOf($owner, 'viewer');
        $member->forceFill(['infodot_user_uuid' => self::PERSON])->save();
        $linked = $this->employeeIn($owner->currentTeam, $member)->fresh();

        $this->assertArrayNotHasKey('infodot_user_uuid', $linked->toArray());
        $this->assertStringNotContainsString(self::PERSON, (string) $linked->toJson());
        $this->actingAs($owner)->get(route('employees.show', $linked))->assertOk()->assertDontSee(self::PERSON);
    }

    public function test_the_migration_adds_nothing_but_the_column_and_can_be_rolled_back(): void
    {
        $this->assertTrue(Schema::hasColumn('employees', 'infodot_user_uuid'));

        $migration = require database_path('migrations/2026_12_07_100000_add_infodot_user_uuid_to_employees.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('employees', 'infodot_user_uuid'));
        $migration->down(); // safe to repeat

        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasColumn('employees', 'infodot_user_uuid'));
    }
}
