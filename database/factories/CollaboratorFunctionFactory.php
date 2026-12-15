<?php

namespace Database\Factories;

use App\Models\CollaboratorFunction;
use Illuminate\Database\Eloquent\Factories\Factory;

class CollaboratorFunctionFactory extends Factory
{
    protected $model = CollaboratorFunction::class;

    public function definition(): array
    {
        return ['name' => 'Função Demo '.fake()->unique()->numberBetween(10, 999), 'active' => true];
    }
}
