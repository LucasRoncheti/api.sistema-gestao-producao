<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StockSupplyUnitTest extends TestCase
{
    use RefreshDatabase;

    public function test_supply_accepts_only_standardized_units(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));

        $this->postJson('/api/v1/stock/supplies', [
            'name' => 'Couro',
            'unit_measure' => 'METROS',
        ])->assertUnprocessable()->assertJsonValidationErrors('unit_measure');

        $this->postJson('/api/v1/stock/supplies', [
            'name' => 'Couro',
            'unit_measure' => 'M2',
        ])->assertCreated()->assertJsonPath('data.unit_measure', 'M2');
    }
}
