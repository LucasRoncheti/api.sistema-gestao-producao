<?php

namespace Database\Factories;

use App\Models\SupplyCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

class SupplyCategoryFactory extends Factory
{
    protected $model = SupplyCategory::class;

    public function definition(): array
    {
        return ['name' => 'Categoria Demo '.fake()->unique()->numberBetween(10, 9999), 'description' => fake()->sentence(), 'status' => 'active'];
    }
}
