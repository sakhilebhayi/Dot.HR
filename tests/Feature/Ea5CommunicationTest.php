<?php

namespace Tests\Feature;

use App\Actions\Hr\DecideLeaveRequest;
use App\Actions\Jetstream\InviteTeamMember;
use App\Livewire\NotificationBell;
use App\Models\Team;
use App\Notifications\LifecycleNotification;
use App\Services\Notify\ForwardNoticesToNotify;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Livewire;
use RuntimeException;
use Tests\Concerns\BuildsHrTeams;
use Tests\TestCase;

/**
 * EA-5 (enterprise readiness audit, communication): E-01 (repo part), E-02, E-03, E-04, E-07, E-08, E-09, F-14.
 */
class Ea5CommunicationTest extends TestCase
{
    use BuildsHrTeams;
    use RefreshDatabase;

    public function test_the_person_hears_about_their_leave_decision_under_the_bell(): void
    {
        $owner = $this->owner();
        $admin = $this->memberOf($owner, 'admin');
        $staff = $this->memberOf($owner, 'viewer');
        $person = $this->employeeIn($owner->currentTeam, $staff);
        $request = $this->leaveFor($person, now()->addWeek()->startOfWeek(), now()->addWeek()->startOfWeek());

        $this->actingAs($admin);
        app(DecideLeaveRequest::class)($admin, $request, 'approved');

        $notice = $staff->fresh()->notifications()->first();
        $this->assertNotNull($notice);
        $this->assertSame('Your leave was approved', $notice->data['title']);
        $this->assertStringContainsString('/leave-requests/'.$request->id, $notice->data['url']);
    }

    public function test_opening_a_notice_marks_it_read_and_goes_where_it_points_but_only_inside_dot_hr(): void
    {
        $owner = $this->owner();
        $owner->notify(new LifecycleNotification('Hello', 'There', route('requests.index')));
        $id = $owner->notifications()->first()->id;

        Livewire::actingAs($owner)->test(NotificationBell::class)->call('open', $id)->assertRedirect(route('requests.index'));
        $this->assertNotNull($owner->notifications()->first()->read_at);

        $this->assertNull(NotificationBell::safeUrl('https://evil.example/phish'));
        $this->assertNull(NotificationBell::safeUrl('//evil.example/x'));
        $this->assertSame('/my-work', NotificationBell::safeUrl('/my-work'));
    }

    public function test_the_notifications_page_pages_everything_and_marks_all_read(): void
    {
        $owner = $this->owner();
        foreach (range(1, 25) as $n) {
            $owner->notify(new LifecycleNotification('Notice '.$n, 'Body', route('dashboard')));
        }

        $this->actingAs($owner)->get(route('notifications.index'))->assertOk()->assertSee('25 notices')->assertSee('HR emails for this business');
        $this->actingAs($owner)->get(route('notifications.index', ['page' => 2]))->assertOk();
        $first = $owner->notifications()->latest()->first();
        $this->actingAs($owner)->get(route('notifications.open', $first->id))->assertRedirect(route('dashboard'));
        $this->actingAs($owner)->post(route('notifications.read-all'))->assertRedirect();
        $this->assertSame(0, $owner->unreadNotifications()->count());
    }

    public function test_optional_emails_can_be_turned_off_but_employment_notices_cannot(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner)->post(route('notifications.preferences'), ['email_optional_updates' => '0'])->assertRedirect();
        $this->assertFalse((bool) $owner->fresh()->email_optional_updates);

        $this->assertTrue(ForwardNoticesToNotify::isOptional('https://hr.test/learning/paths/3'));
        $this->assertTrue(ForwardNoticesToNotify::isOptional('https://hr.test/schedule/swaps'));
        $this->assertFalse(ForwardNoticesToNotify::isOptional('https://hr.test/leave-requests/4'));
        $this->assertFalse(ForwardNoticesToNotify::isOptional('https://hr.test/my-work/certificates/2'), 'a certificate of service is about leaving');
    }

    public function test_an_invitation_that_cannot_be_emailed_is_withdrawn_with_a_plain_message(): void
    {
        $owner = $this->owner();
        Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp down'));

        try {
            app(InviteTeamMember::class)->invite($owner, $owner->currentTeam, 'new.person@example.test', 'viewer');
            $this->fail('expected a validation message');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('email', $e->errors());
        }

        $this->assertSame(0, Team::find($owner->currentTeam->id)->teamInvitations()->count());
    }

    public function test_the_bell_no_longer_marks_everything_read_on_a_refresh_event(): void
    {
        $method = new \ReflectionMethod(NotificationBell::class, 'markAllAsRead');

        $this->assertSame([], $method->getAttributes(On::class));
    }

    public function test_mail_config_tool_exists_and_never_prints_values(): void
    {
        $workflow = (string) file_get_contents(base_path('.github/workflows/mail-config.yml'));

        $this->assertStringContainsString('status|copy|test', $workflow);
        $this->assertStringContainsString('MAIL_FROM_NAME="Dot.HR"', $workflow);
        $this->assertStringNotContainsString('cat .env', $workflow);
    }
}
