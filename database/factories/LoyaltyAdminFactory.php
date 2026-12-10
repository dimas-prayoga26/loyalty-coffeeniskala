<?php

namespace Database\Factories;

use App\Models\LoyaltyAdmin;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<LoyaltyAdmin>
 */
class LoyaltyAdminFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'password' => 'rahasia-admin',
            'remember_token' => Str::random(10),
        ];
    }
}
