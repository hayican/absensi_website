<?php

namespace Database\Factories;

use App\Enums\UserRole;
use App\Models\Location;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected static ?string $password;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nik' => fake()->unique()->numerify('EMP######'),
            'name' => fake()->name(),
            'phone' => fake()->numerify('08##########'),
            'nik_ktp' => fake()->unique()->numerify('################'),
            'birth_date' => now()->subYears(25)->toDateString(),
            'marital_status' => 'BELUM_MENIKAH',
            'religion' => 'ISLAM',
            'ktp_address' => fake()->address(),
            'current_address' => fake()->address(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'must_change_password' => false,
            'role' => UserRole::EMPLOYEE,
            'office_location_id' => Location::factory(),
            'default_shift_pattern_id' => null,
            'join_date' => now()->subYears(2)->toDateString(),
            'employment_status' => 'TETAP',
            'contract_end_date' => null,
            'bank_account_number' => fake()->numerify('##########'),
            'bank_name' => 'BCA',
            'reference_photo_url' => null,
            'consent_accepted_at' => now(),
            'is_active' => true,
            'remember_token' => Str::random(10),
        ];
    }

    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
