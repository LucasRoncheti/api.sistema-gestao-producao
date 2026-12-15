<?php

namespace Database\Factories;

use App\Models\Supply;
use Illuminate\Database\Eloquent\Factories\Factory;

class SupplyFactory extends Factory
{
    protected $model = Supply::class;

    public function definition(): array
    {
        $stock = fake()->randomFloat(4, 0, 800);

        return [
            'name' => 'Insumo Demo '.fake()->unique()->numberBetween(1000, 999999),
            'description' => fake()->sentence(),
            'unit_measure' => fake()->randomElement(['UN', 'M', 'M2', 'KG', 'L']),
            'current_stock' => $stock,
            'minimum_stock' => fake()->randomFloat(4, 0, min(100, $stock)),
            'status' => 'active',
        ];
    }
}
