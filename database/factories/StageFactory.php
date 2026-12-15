<?php

namespace Database\Factories;

use App\Models\Stage;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class StageFactory extends Factory
{
    protected $model = Stage::class;

    public function definition(): array
    {
        $name = fake()->unique()->words(2, true);

        return ['stage_key' => 'demo-'.Str::slug($name), 'stage_name' => Str::title($name), 'active' => true];
    }
}
