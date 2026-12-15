<?php

namespace Database\Factories;

use App\Models\SupplyCategory;
use App\Models\SupplySubcategory;
use Illuminate\Database\Eloquent\Factories\Factory;

class SupplySubcategoryFactory extends Factory
{
    protected $model = SupplySubcategory::class;

    public function definition(): array
    {
        return ['category_id' => SupplyCategory::factory(), 'name' => 'Subcategoria Demo '.fake()->unique()->numberBetween(10, 99999), 'description' => fake()->sentence(), 'status' => 'active'];
    }
}
