<?php

namespace Tests\Feature;

use App\Models\LabelPrintEvent;
use App\Models\Orders;
use App\Models\Products;
use App\Models\Stage;
use App\Models\StageQueue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LabelEndpointsTest extends TestCase
{
    use RefreshDatabase;

    public function test_get_production_labels_returns_products_from_in_progress_orders_with_barcode(): void
    {
        $admin = $this->createUser('admin', 100001);
        Sanctum::actingAs($admin);

        $productIncluded = $this->createProduct(orderStatus: 'in_progress', productStatus: 'pending', barcode: 1111111111, externalItemId: 10001);
        $this->createProduct(orderStatus: 'pending', productStatus: 'pending', barcode: 2222222222, externalItemId: 10002);

        $response = $this->getJson('/api/v1/labels/production');

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_id', $productIncluded->id)
            ->assertJsonPath('data.0.print_count', 0)
            ->assertJsonPath('data.0.first_printed_at', null)
            ->assertJsonPath('data.0.last_printed_at', null);
    }

    public function test_get_production_labels_does_not_depend_on_product_status(): void
    {
        $admin = $this->createUser('admin', 100002);
        Sanctum::actingAs($admin);

        $pendingProduct = $this->createProduct(orderStatus: 'in_progress', productStatus: 'pending', barcode: 3333333333, externalItemId: 10003);
        $doneProduct = $this->createProduct(orderStatus: 'in_progress', productStatus: 'done', barcode: 4444444444, externalItemId: 10004);

        $response = $this->getJson('/api/v1/labels/production');

        $response->assertOk()
            ->assertJsonPath('status', 'success');

        $ids = collect($response->json('data'))->pluck('product_id')->all();

        $this->assertContains($pendingProduct->id, $ids);
        $this->assertContains($doneProduct->id, $ids);
    }

    public function test_get_production_labels_returns_correct_print_metrics(): void
    {
        $admin = $this->createUser('admin', 100003);
        Sanctum::actingAs($admin);

        $product = $this->createProduct(orderStatus: 'in_progress', productStatus: 'pending', barcode: 5555555555, externalItemId: 10005);

        LabelPrintEvent::query()->create([
            'product_id' => $product->id,
            'product_barcode' => (string) $product->product_barcode,
            'printed_by_user_id' => $admin->id,
            'printed_at' => Carbon::parse('2026-03-01 10:00:00'),
        ]);

        LabelPrintEvent::query()->create([
            'product_id' => $product->id,
            'product_barcode' => (string) $product->product_barcode,
            'printed_by_user_id' => $admin->id,
            'printed_at' => Carbon::parse('2026-03-01 11:30:00'),
        ]);

        $response = $this->getJson('/api/v1/labels/production');

        $response->assertOk()
            ->assertJsonPath('data.0.print_count', 2)
            ->assertJsonPath('data.0.first_printed_at', '2026-03-01 10:00:00')
            ->assertJsonPath('data.0.last_printed_at', '2026-03-01 11:30:00');
    }

    public function test_post_print_events_creates_events_and_returns_processed(): void
    {
        $admin = $this->createUser('admin', 100004);
        Sanctum::actingAs($admin);

        $productA = $this->createProduct(orderStatus: 'in_progress', productStatus: 'pending', barcode: 6666666661, externalItemId: 10006);
        $productB = $this->createProduct(orderStatus: 'in_progress', productStatus: 'done', barcode: 6666666662, externalItemId: 10007);

        $response = $this->postJson('/api/v1/labels/print-events', [
            'items' => [
                ['product_id' => $productA->id, 'product_barcode' => (string) $productA->product_barcode],
                ['product_id' => $productB->id, 'product_barcode' => (string) $productB->product_barcode],
            ],
        ]);

        $response->assertCreated()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.processed', 2);

        $this->assertDatabaseCount('label_print_events', 2);
        $this->assertDatabaseHas('label_print_events', [
            'product_id' => $productA->id,
            'product_barcode' => (string) $productA->product_barcode,
            'printed_by_user_id' => $admin->id,
        ]);
    }

    public function test_post_print_events_fails_when_barcode_mismatches_product(): void
    {
        $admin = $this->createUser('admin', 100005);
        Sanctum::actingAs($admin);

        $product = $this->createProduct(orderStatus: 'in_progress', productStatus: 'pending', barcode: 7777777777, externalItemId: 10008);

        $response = $this->postJson('/api/v1/labels/print-events', [
            'items' => [
                ['product_id' => $product->id, 'product_barcode' => '9999999999'],
            ],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.product_barcode']);

        $this->assertDatabaseCount('label_print_events', 0);
    }

    public function test_label_endpoints_require_authentication_and_authorization(): void
    {
        $product = $this->createProduct(orderStatus: 'in_progress', productStatus: 'pending', barcode: 8888888888, externalItemId: 10009);

        $this->getJson('/api/v1/labels/production')->assertStatus(401);
        $this->postJson('/api/v1/labels/print-events', [
            'items' => [
                ['product_id' => $product->id, 'product_barcode' => (string) $product->product_barcode],
            ],
        ])->assertStatus(401);

        $operator = $this->createUser('operator', 100006);
        Sanctum::actingAs($operator);

        $this->getJson('/api/v1/labels/production')->assertStatus(403);
        $this->postJson('/api/v1/labels/print-events', [
            'items' => [
                ['product_id' => $product->id, 'product_barcode' => (string) $product->product_barcode],
            ],
        ])->assertStatus(403);
    }

    private function createProduct(string $orderStatus, string $productStatus, int $barcode, int $externalItemId): Products
    {
        $stage = Stage::query()->create([
            'stage_key' => 'stage_'.$externalItemId,
            'stage_name' => 'Etapa '.$externalItemId,
            'active' => true,
        ]);

        $queue = StageQueue::query()->create([
            'queue_name' => 'Fila '.$externalItemId,
            'queue_notes' => null,
            'active' => true,
        ]);

        $orderCode = 'ORD-'.$externalItemId;

        Orders::query()->create([
            'order_id' => $orderCode,
            'client_id' => $externalItemId,
            'order_sequence' => (string) $externalItemId,
            'client_name' => 'Cliente '.$externalItemId,
            'order_notes' => null,
            'order_date' => now(),
            'order_status' => $orderStatus,
        ]);

        return Products::query()->create([
            'order_id' => $orderCode,
            'product_description' => 'Produto '.$externalItemId,
            'product_notes' => null,
            'product_status' => $productStatus,
            'current_stage_id' => $stage->id,
            'stage_queue_id' => $queue->id,
            'product_barcode' => $barcode,
            'external_item_id' => $externalItemId,
            'external_product_id' => $externalItemId + 999,
        ]);
    }

    private function createUser(string $role, int $barcode): User
    {
        return User::factory()->create([
            'role' => $role,
            'status' => true,
            'barcode' => $barcode,
        ]);
    }
}

