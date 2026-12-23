<?php

namespace Database\Factories;

use App\Models\GantiHariRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GantiHariRequest>
 */
class GantiHariRequestFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'source_date' => now()->subDays(3)->toDateString(),
            'target_date' => now()->addDays(3)->toDateString(),
            'reason' => fake()->sentence(),
            'status' => 'PENDING',
        ];
    }
}
