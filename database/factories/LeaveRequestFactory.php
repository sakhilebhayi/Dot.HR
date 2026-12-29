<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LeaveRequest>
 */
class LeaveRequestFactory extends Factory
{
    public function definition(): array
    {
        $start = fake()->dateTimeBetween('-2 months', '+1 month')->setTime(0, 0); // whole days, as the form sends them

        return [
            'team_id' => Team::factory(),
            'employee_id' => Employee::factory(),
            'type' => fake()->randomElement(['annual', 'sick', 'unpaid', 'other']),
            'leave_type_id' => fn (array $attributes) => LeaveType::withoutTeamScope(
                fn () => LeaveType::where('team_id', $attributes['team_id'])->where('slug', $attributes['type'])->value('id')
            ),
            'half_day' => null,
            'start_date' => $start,
            'end_date' => (clone $start)->modify('+'.fake()->numberBetween(1, 7).' days'),
            'reason' => fake()->optional(0.5)->sentence(8),
            'status' => 'pending',
            'requested_by' => User::factory(),
            'reviewed_by' => null,
            'reviewed_at' => null,
        ];
    }

    public function approved(): static
    {
        return $this->state(fn () => [
            'status' => 'approved',
            'reviewed_at' => now(),
        ]);
    }
}
