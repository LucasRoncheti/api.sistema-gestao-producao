<?php

namespace Database\Factories;

use App\Models\Orders;
use App\Models\Products;
use Illuminate\Database\Eloquent\Factories\Factory;

class ProductsFactory extends Factory
{
    protected $model = Products::class;

    public function definition(): array
    {
        return [
            'order_id' => Orders::factory(),
            'product_description' => 'Item Demo '.fake()->words(3, true),
            'product_quantity' => fake()->numberBetween(1, 12),
            'product_status' => 'pending',
            'external_item_id' => fake()->unique()->numberBetween(1000000, 999999999),
            'external_additional_info' => ['origem' => 'seeder'],
            'product_notes' => fake()->optional()->sentence(),
        ];
    }
}
