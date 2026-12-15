<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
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
            'status' => true,
            'remember_token' => Str::random(10),
        ];
    }

    public function admin(): static
    {
        return $this->state(fn () => ['role' => 'admin']);
    }

    public function operator(): static
    {
        return $this->state(fn () => ['role' => 'operator', 'pin_login_enabled' => true, 'pin_hash' => Hash::make('1234')]);
    }

    public function panel(): static
    {
        return $this->state(fn () => ['role' => 'painel', 'pin_login_enabled' => false]);
    }
}
