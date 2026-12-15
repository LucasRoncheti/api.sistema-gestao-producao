<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\User>
 */
class UserFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'login' => fake()->unique()->userName(),
            'barcode' => fake()->unique()->numberBetween(10000000, 99999999),
            'password' => Hash::make('password'),
            'role' => fake()->randomElement(['admin', 'operator']),
            'remember_token' => Str::random(10),
        ];
    }
}
