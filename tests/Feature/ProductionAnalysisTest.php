<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\Products;
use App\Models\Stage;
use App\Models\Stage_log;
use App\Models\StageChecklistSubmission;
use App\Models\StageLogPause;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductionAnalysisTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-16 12:00:00');
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function execution(int $number, string $start = '2026-11-16 08:00:00', ?string $end = '2026-11-16 10:00:00'): array
    {
        $order = Orders::create(['order_id' => 'ANALYSIS-'.$number, 'order_sequence' => $number, 'client_id' => $number, 'client_name' => 'Cliente '.$number, 'order_date' => now(), 'order_status' => 'in_progress']);
        $product = Products::create(['order_id' => $order->order_id, 'product_description' => 'Cadeira', 'product_quantity' => 2, 'product_status' => 'in_progress', 'external_item_id' => $number]);
        $stage = Stage::create(['stage_key' => 'analysis-'.$number, 'stage_name' => 'Corte', 'active' => true]);
        $log = Stage_log::create(['product_id' => $product->id, 'stage_id' => $stage->id, 'user_id' => auth()->id(), 'started_at' => $start, 'stopped_at' => $end]);

        return [$order, $log];
    }

    private function report(array $ids, array $extra = [])
    {
        return $this->getJson('/api/v1/dashboard/production-analysis?'.http_build_query(['order_ids' => $ids] + $extra));
    }

    public function test_report_unifies_overlapping_pauses_clips_intervals_and_exposes_signature(): void
    {
        [$order, $log] = $this->execution(10432);
        foreach ([['07:50', '08:20'], ['08:10', '08:30'], ['09:50', '10:30']] as [$start, $end]) {
            StageLogPause::create(['stage_log_id' => $log->id, 'user_id' => auth()->id(), 'pause_scope' => 'product', 'pause_type' => 'manual', 'reason' => 'Ajuste', 'paused_at' => '2026-11-16 '.$start, 'resumed_at' => '2026-11-16 '.$end]);
        }
        StageChecklistSubmission::create(['stage_log_id' => $log->id, 'product_id' => $log->product_id, 'stage_id' => $log->stage_id, 'user_id' => auth()->id(), 'collaborator_name' => 'Pessoa que assinou', 'completed_at' => '2026-11-16 10:00:00', 'observations' => 'Conferido']);
        $this->report([$order->id])->assertOk()
            ->assertJsonPath('data.orders.0.paused_seconds', 2400)
            ->assertJsonPath('data.orders.0.productive_seconds', 4800)
            ->assertJsonPath('data.orders.0.lead_seconds', 7200)
            ->assertJsonPath('data.orders.0.executions.0.signature.name', 'Pessoa que assinou')
            ->assertJsonPath('data.orders.0.executions.0.signature.observations', 'Conferido')
            ->assertJsonCount(3, 'data.orders.0.executions.0.pauses');
    }

    public function test_multiple_orders_include_only_selected_orders_and_open_timings_are_provisional(): void
    {
        [$first] = $this->execution(100);
        [$second, $log] = $this->execution(101, '2026-11-16 11:00:00', null);
        $this->execution(102);
        StageLogPause::create(['stage_log_id' => $log->id, 'user_id' => auth()->id(), 'pause_scope' => 'general', 'pause_type' => 'manual', 'reason' => 'Pausa geral', 'paused_at' => '2026-11-16 11:30:00']);
        $this->report([$first->id, $second->id])->assertOk()->assertJsonCount(2, 'data.orders')
            ->assertJsonPath('data.orders.1.productive_seconds', 1800)
            ->assertJsonPath('data.orders.1.paused_seconds', 1800)
            ->assertJsonPath('data.orders.1.executions.0.ended_at', null)
            ->assertJsonPath('data.orders.1.executions.0.pauses.0.scope', 'Geral');
    }

    public function test_search_period_locates_orders_without_clipping_selected_history(): void
    {
        [$order] = $this->execution(10432, '2026-11-15 08:00:00', '2026-11-15 10:00:00');
        $this->getJson('/api/v1/dashboard/production-analysis?q=10432&from=2026-11-16&to=2026-11-16')->assertOk()->assertJsonCount(0, 'data.candidates');
        $this->getJson('/api/v1/dashboard/production-analysis?q=10432')->assertOk()->assertJsonPath('data.candidates.0.id', $order->id);
        $this->report([$order->id], ['from' => '2026-11-16', 'to' => '2026-11-16'])->assertOk()->assertJsonPath('data.orders.0.productive_seconds', 7200);
        $this->report([$order->id], ['product' => 'Produto ausente'])->assertOk()->assertJsonCount(0, 'data.orders.0.executions')->assertJsonPath('data.orders.0.has_timing', false);
    }

    public function test_invalid_times_are_flagged_and_not_included_in_metrics(): void
    {
        [$order] = $this->execution(10, '2026-11-16 10:00:00', '2026-11-16 08:00:00');
        $this->report([$order->id])->assertOk()->assertJsonPath('data.orders.0.has_timing', false)->assertJsonPath('data.orders.0.lead_seconds', null)->assertJsonPath('data.orders.0.executions.0.valid', false);
        [$future] = $this->execution(11, '2026-11-16 10:00:00', '2026-11-17 08:00:00');
        $this->report([$future->id])->assertOk()->assertJsonPath('data.orders.0.has_timing', false);
    }

    public function test_authorization_and_filter_validation(): void
    {
        $this->report([999999])->assertUnprocessable();
        $this->getJson('/api/v1/dashboard/production-analysis?from=2026-11-16&to=2026-11-01')->assertUnprocessable();
        $this->getJson('/api/v1/dashboard/production-analysis?to=2026-11-16')->assertOk();
        $this->getJson('/api/v1/dashboard/production-analysis?from=2026-11-16')->assertOk();
        Sanctum::actingAs(User::factory()->create(['role' => 'operator', 'status' => true]));
        $this->getJson('/api/v1/dashboard/production-analysis')->assertForbidden();
        $this->report([1])->assertForbidden();
    }

    public function test_new_fields_status_and_customer_search_preserve_the_existing_report(): void
    {
        [$order] = $this->execution(200);
        $this->getJson('/api/v1/dashboard/production-analysis?q=Cliente%20200&status=in_progress')->assertOk()->assertJsonPath('data.candidates.0.id', $order->id);
        $this->getJson('/api/v1/dashboard/production-analysis?q=200&status=done')->assertOk()->assertJsonCount(0, 'data.candidates');
        $this->report([$order->id], ['status' => 'invalid'])->assertUnprocessable();
        $this->report([$order->id])->assertOk()->assertJsonPath('data.orders.0.distribution.productive_seconds', 7200)->assertJsonPath('data.orders.0.distribution.waiting_seconds', 0)->assertJsonPath('data.product_options.0', 'Cadeira');
        $this->report([$order->id], ['product' => 'Ausente'])->assertOk()->assertJsonPath('data.orders.0.distribution', null)->assertJsonPath('data.product_options.0', 'Cadeira');
    }
}
