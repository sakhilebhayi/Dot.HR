<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsHrTeams;
use Tests\TestCase;

/**
 * EA-6 (enterprise readiness audit, UX and accessibility). The full rendered check is the axe sweep in CI
 * (tests/a11y/sweep.mjs); these pin the server-side parts.
 */
class Ea6InterfaceTest extends TestCase
{
    use BuildsHrTeams;
    use RefreshDatabase;

    public function test_pages_say_where_you_are_in_their_title(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)->get(route('leave-requests.index'))->assertSee('<title>Leave · Dot.HR</title>', false);
        $this->actingAs($owner)->get(route('employees.create'))->assertSee('<title>Employees: new · Dot.HR</title>', false);
        $this->actingAs($owner)->get(route('profile.show'))->assertSee('<title>Your profile · Dot.HR</title>', false);
        $this->get(route('policy.show'))->assertSee('<title>Privacy policy · Dot.HR</title>', false)->assertSee('<h1>Privacy policy</h1>', false);
    }

    public function test_profile_and_team_settings_have_one_heading_and_register_controls(): void
    {
        $owner = $this->owner();

        $profile = $this->actingAs($owner)->get(route('profile.show'))->assertOk()->getContent();
        $this->assertSame(1, substr_count($profile, '<h1'));
        $this->assertStringNotContainsString('bg-[var(--ink)]', $profile, 'the old theme variables are gone');
        $this->assertStringContainsString('dot-btn dot-btn-primary', $profile);

        $team = $this->actingAs($owner)->get(route('teams.show', $owner->currentTeam))->assertOk()->getContent();
        $this->assertSame(1, substr_count($team, '<h1'));
    }

    public function test_avatars_are_drawn_here_not_fetched_from_another_host(): void
    {
        $owner = $this->owner();

        $this->assertStringStartsWith('data:image/svg+xml;base64,', $owner->profile_photo_url);
        $this->assertStringNotContainsString('ui-avatars.com', $this->actingAs($owner)->get(route('teams.show', $owner->currentTeam))->getContent());
    }

    public function test_scrollable_tables_are_keyboard_regions(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)->get(route('audit-log.index'))->assertSee('tabindex="0" role="region" aria-label="Audit log entries"', false);
    }
}
