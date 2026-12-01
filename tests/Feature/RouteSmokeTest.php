<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Tests\TestCase;

/**
 * EA-8 (Q-07): every page an HR administrator can open answers without a server error, with real records bound to its
 * parameters (the demo seeder's business). Pages that need a record the seeder does not make are skipped and listed.
 */
class RouteSmokeTest extends TestCase
{
    use RefreshDatabase;

    /** Route parameter => the seeded record's id. */
    private const IDS = ['employee' => 1, 'leave_request' => 1, 'leaveRequest' => 1, 'position' => 1, 'leave_type' => 1, 'leaveType' => 1, 'team' => 1];

    public function test_every_reachable_page_answers_without_a_server_error(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::query()->where('email', 'test@example.com')->firstOrFail();

        $checked = 0;
        $failures = [];

        foreach (Router::getRoutes() as $route) {
            /** @var Route $route */
            if (! in_array('GET', $route->methods(), true) || $this->skip($route)) {
                continue;
            }

            $params = [];
            foreach ($route->parameterNames() as $name) {
                if (! isset(self::IDS[$name])) {
                    continue 2;
                }
                $params[$name] = self::IDS[$name];
            }

            $status = $this->actingAs($admin)->get(route($route->getName(), $params))->getStatusCode();
            $checked++;
            if ($status >= 500) {
                $failures[] = $route->getName().' => '.$status;
            }
        }

        $this->assertGreaterThan(60, $checked, 'the smoke test reached the application');
        $this->assertSame([], $failures);
    }

    private function skip(Route $route): bool
    {
        $name = (string) $route->getName();

        return $name === ''
            || str_starts_with($route->uri(), '_')                       // framework internals
            || str_contains($name, 'export') || str_ends_with($name, '.csv') || str_contains($name, 'download')
            || str_contains($name, '.file') || $name === 'employees.personal-data' || str_contains($name, 'my-data')
            || str_starts_with($name, 'dotsso.') || str_starts_with($name, 'sanctum.') || str_starts_with($name, 'livewire.')
            || str_starts_with($name, 'ignition.') || in_array($name, ['logout', 'ready'], true)
            || str_starts_with($name, 'two-factor.') || str_starts_with($name, 'password.');
    }
}
