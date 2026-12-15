<?php

namespace Database\Factories;

use App\Models\Collaborator;
use App\Models\CollaboratorFunction;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

class CollaboratorFactory extends Factory
{
    protected $model = Collaborator::class;

    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'function' => 'Operador de produção',
            'function_id' => CollaboratorFunction::factory(),
            'pattern_hash' => Hash::make((string) fake()->unique()->numberBetween(1234, 9876)),
            'active' => true,
        ];
    }
}
