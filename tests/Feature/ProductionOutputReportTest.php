<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\Products;
use App\Models\Stage;
use App\Models\Stage_log;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductionOutputReportTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_admin_can_get_produced_quantities_grouped_by_product_and_period(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-23 12:00:00'));

        $admin = User::factory()->create([
            'role' => 'admin',
            'status' => true,
        ]);
        Sanctum::actingAs($admin);

        $stage = Stage::query()->create([
            'stage_key' => 'embalagem_relatorio',
            'stage_name' => 'Embalagem',
            'active' => true,
        ]);

        Orders::query()->create([
            'order_id' => 'ORD-REPORT-1',
            'order_sequence' => 5001,
            'client_id' => 5001,
            'client_name' => 'Cliente relatório',
            'order_date' => now(),
            'order_status' => 'done',
        ]);

        $this->finishedProduct($stage, 101, 9001, 'Kit Nail Designer', 4, '2026-07-22 15:00:00');
        $this->finishedProduct($stage, 102, 9001, 'Kit Nail Designer', 6, '2026-07-23 09:00:00');
        $this->finishedProduct($stage, 103, 9002, 'Mesa MDF Linea', 2.5, '2026-07-20 11:00:00');
        $this->finishedProduct($stage, 104, 9001, 'Kit Nail Designer', 50, '2026-06-01 11:00:00');

        $response = $this->getJson('/api/v1/dashboard/production-output?days=7');

        $response->assertOk()
            ->assertJsonPath('data.period.days', 7)
            ->assertJsonPath('data.period.from', '2026-07-17')
            ->assertJsonPath('data.period.to', '2026-07-23')
            ->assertJsonPath('data.summary.total_units', 12.5)
            ->assertJsonPath('data.summary.product_types', 2)
            ->assertJsonPath('data.summary.completed_items', 3)
            ->assertJsonPath('data.items.0.product_name', 'Kit Nail Designer')
            ->assertJsonPath('data.items.0.quantity', 10)
            ->assertJsonPath('data.items.0.completed_items', 2)
            ->assertJsonPath('data.items.1.product_name', 'Mesa MDF Linea')
            ->assertJsonPath('data.items.1.quantity', 2.5)
            ->assertJsonCount(7, 'data.daily');
    }

    public function test_operator_cannot_access_production_output_report(): void
    {
        $operator = User::factory()->create([
            'role' => 'operator',
            'status' => true,
        ]);
        Sanctum::actingAs($operator);

        $this->getJson('/api/v1/dashboard/production-output?days=30')->assertForbidden();
    }

    public function test_report_rejects_unsupported_period(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'status' => true,
        ]);
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/dashboard/production-output?days=12')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('days');
    }

    private function finishedProduct(
        Stage $stage,
        int $externalItemId,
        int $externalProductId,
        string $description,
        float $quantity,
        string $completedAt,
    ): void {
        $product = Products::query()->create([
            'order_id' => 'ORD-REPORT-1',
            'product_description' => $description,
            'product_quantity' => $quantity,
            'product_status' => 'done',
            'is_removed' => false,
            'current_stage_id' => $stage->id,
            'external_item_id' => $externalItemId,
            'external_product_id' => $externalProductId,
        ]);

        Stage_log::query()->create([
            'product_id' => $product->id,
            'stage_id' => $stage->id,
            'started_at' => Carbon::parse($completedAt)->subHour(),
            'stopped_at' => Carbon::parse($completedAt),
        ]);
    }
}
