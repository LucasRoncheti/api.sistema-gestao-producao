<?php

namespace Database\Factories;

use App\Models\Orders;
use Illuminate\Database\Eloquent\Factories\Factory;

class OrdersFactory extends Factory
{
    protected $model = Orders::class;

    public function definition(): array
    {
        $sequence = fake()->unique()->numberBetween(100000, 9999999);

        return [
            'order_id' => 'DEMO-'.$sequence,
            'order_sequence' => (string) $sequence,
            'order_type' => 'customer',
            'client_id' => fake()->numberBetween(1000, 999999),
            'client_name' => fake()->company(),
            'client_address' => fake()->streetAddress(),
            'client_city' => fake()->city(),
            'client_state' => fake()->stateAbbr(),
            'order_notes' => fake()->optional()->sentence(),
            'order_date' => fake()->dateTimeBetween('-180 days', 'now'),
            'order_status' => fake()->randomElement(['pending', 'in_progress', 'done']),
            'external_status' => 'Em andamento',
            'order_total' => fake()->randomFloat(2, 500, 30000),
            'external_payload' => ['origem' => 'seeder', 'demo' => true],
            'external_synced_at' => now(),
            'production_priority' => fake()->numberBetween(1, 5),
            'invoice_issued' => fake()->boolean(35),
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
}
