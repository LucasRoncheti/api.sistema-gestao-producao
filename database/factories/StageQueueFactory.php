<?php

namespace Database\Factories;

use App\Models\StageQueue;
use Illuminate\Database\Eloquent\Factories\Factory;

class StageQueueFactory extends Factory
{
    protected $model = StageQueue::class;

    public function definition(): array
    {
        return ['queue_name' => 'Fila Demo '.fake()->unique()->numberBetween(100, 9999), 'queue_notes' => fake()->sentence(), 'active' => true];
    }
}
