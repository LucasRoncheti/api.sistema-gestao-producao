<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\ProductionItemQueue;
use App\Models\Products;
use App\Models\QueueParallelStage;
use App\Models\Stage;
use App\Models\Stage_log;
use App\Models\StageQueue;
use App\Models\StageQueueStage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductionItemIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_finishing_main_stage_moves_only_the_selected_order_item(): void
    {
        [$main, $next, $parallel, $items] = $this->scenario();
        QueueParallelStage::query()->delete();
        $this->log($items[0], $main);
        $otherLog = $this->log($items[1], $main);
        $this->finish($items[0], $main)->assertOk();
        $this->assertSame($next->id, $items[0]->fresh()->current_stage_id);
        $this->assertSame($main->id, $items[1]->fresh()->current_stage_id);
        $this->assertNull($otherLog->fresh()->stopped_at);
        $this->assertSame([$items[0]->product_id], $this->visibleProductIds($next));
        $this->assertSame([$items[1]->product_id], $this->visibleProductIds($main));
        $this->assertDatabaseHas('orders', ['order_id' => 'ISOLATION-1', 'order_status' => 'in_progress']);
    }

    public function test_finishing_parallel_stage_releases_only_the_item_with_completed_main_stage(): void
    {
        [$main, $next, $parallel, $items] = $this->scenario();
        $this->log($items[0], $main, true);
        $this->log($items[0], $parallel);
        $otherMain = $this->log($items[1], $main);
        $otherParallel = $this->log($items[1], $parallel);
        $this->finish($items[0], $parallel)->assertOk();
        $this->assertSame($next->id, $items[0]->fresh()->current_stage_id);
        $this->assertSame($main->id, $items[1]->fresh()->current_stage_id);
        $this->assertNull($otherMain->fresh()->stopped_at);
        $this->assertNull($otherParallel->fresh()->stopped_at);
        $this->assertSame([$items[0]->product_id], $this->visibleProductIds($next));
        $this->assertSame([$items[1]->product_id], $this->visibleProductIds($parallel));
    }

    public function test_main_completion_waits_for_parallel_and_parallel_completion_waits_for_main(): void
    {
        [$main, $next, $parallel, $items] = $this->scenario();
        $this->log($items[0], $main);
        $this->log($items[1], $parallel);
        $this->finish($items[0], $main)->assertOk();
        $this->finish($items[1], $parallel)->assertOk();
        $this->assertSame($main->id, $items[0]->fresh()->current_stage_id);
        $this->assertSame($main->id, $items[1]->fresh()->current_stage_id);
        $this->assertSame([], $this->visibleProductIds($next));
    }

    public function test_dashboard_can_show_parallel_items_without_finishing_or_advancing_them(): void
    {
        [$main, $next, $parallel, $items] = $this->scenario();
        $before = $items->map(fn ($item) => $item->fresh()->getAttributes())->all();
        $ids = $items->pluck('product_id')->all();
        $this->assertSame($ids, $this->visibleProductIds($main));
        $this->assertSame($ids, $this->visibleProductIds($parallel));
        $this->assertSame([], $this->visibleProductIds($next));
        $this->assertDatabaseCount('stages_logs', 0);
        $this->assertSame($before, $items->map(fn ($item) => $item->fresh()->getAttributes())->all());
    }

    public function test_parallel_waiting_preview_does_not_allow_start_before_its_window(): void
    {
        [$main, $next, $parallel, $items] = $this->scenario();
        QueueParallelStage::query()->update(['parallel_start_order' => 2, 'parallel_end_order' => 2]);
        $this->assertCount(2, $this->visibleProductIds($parallel));
        $this->postJson('/api/v1/production/products/start', $this->payload($items[0], $parallel))->assertConflict();
        $this->assertDatabaseCount('stages_logs', 0);
        $this->assertSame($main->id, $items[0]->fresh()->current_stage_id);
    }

    public function test_finishing_without_start_or_finishing_twice_cannot_advance_other_items(): void
    {
        [$main, $next, $parallel, $items] = $this->scenario();
        QueueParallelStage::query()->delete();
        $this->finish($items[0], $main)->assertConflict();
        $this->log($items[0], $main);
        $this->finish($items[0], $main)->assertOk();
        $this->finish($items[0], $main)->assertConflict();
        $this->assertSame($next->id, $items[0]->fresh()->current_stage_id);
        $this->assertSame($main->id, $items[1]->fresh()->current_stage_id);
    }

    public function test_explicit_stage_finishes_parallel_log_even_when_main_log_is_newer(): void
    {
        [$main, $next, $parallel, $items] = $this->scenario();
        $parallelLog = $this->log($items[0], $parallel);
        $mainLog = $this->log($items[0], $main);
        $this->finish($items[0], $parallel)->assertOk();
        $this->assertNotNull($parallelLog->fresh()->stopped_at);
        $this->assertNull($mainLog->fresh()->stopped_at);
        $this->assertSame($main->id, $items[0]->fresh()->current_stage_id);
    }

    public function test_finishing_one_queue_does_not_complete_same_product_in_another_queue(): void
    {
        [$main, $next, $parallel, $items] = $this->scenario();
        $queue = StageQueue::create(['queue_name' => 'Segunda fila', 'active' => true]);
        foreach ([[$main, 1], [$next, 2]] as [$stage, $position]) {
            StageQueueStage::create(['stage_queue_id' => $queue->id, 'stage_id' => $stage->id, 'stage_order' => $position, 'active' => true]);
        }
        $second = ProductionItemQueue::create([
            'product_id' => $items[0]->product_id, 'stage_queue_id' => $queue->id,
            'current_stage_id' => $main->id, 'position' => 2, 'status' => 'in_progress',
        ]);
        $this->log($items[0], $main, true);
        $this->log($items[0], $parallel);
        $secondLog = $this->log($second, $main);
        $this->finish($items[0], $parallel)->assertOk();
        $this->assertSame($next->id, $items[0]->fresh()->current_stage_id);
        $this->assertSame($main->id, $second->fresh()->current_stage_id);
        $this->assertNull($secondLog->fresh()->stopped_at);
    }

    private function scenario(): array
    {
        $main = Stage::create(['stage_key' => 'main', 'stage_name' => 'Principal', 'active' => true]);
        $next = Stage::create(['stage_key' => 'next', 'stage_name' => 'Próxima', 'active' => true]);
        $parallel = Stage::create(['stage_key' => 'parallel', 'stage_name' => 'Paralela', 'active' => true]);
        $queue = StageQueue::create(['queue_name' => 'Fila teste', 'active' => true]);
        foreach ([[$main, 1], [$next, 2], [$parallel, 3]] as [$stage, $position]) {
            StageQueueStage::create(['stage_queue_id' => $queue->id, 'stage_id' => $stage->id, 'stage_order' => $position, 'active' => true]);
        }
        QueueParallelStage::create(['stage_queue_id' => $queue->id, 'stage_id' => $parallel->id, 'parallel_start_order' => 1, 'parallel_end_order' => 1, 'active' => true]);
        $operator = User::factory()->create(['role' => 'operator', 'status' => true]);
        $operator->stages()->attach([$main->id, $next->id, $parallel->id], ['active' => true]);
        Sanctum::actingAs($operator);
        Orders::create(['order_id' => 'ISOLATION-1', 'client_id' => 1, 'order_sequence' => '1', 'client_name' => 'Cliente teste', 'order_date' => now(), 'order_status' => 'in_progress']);
        $items = collect([1, 2])->map(function ($index) use ($queue, $main) {
            $product = Products::create([
                'order_id' => 'ISOLATION-1', 'product_description' => 'Item '.$index,
                'product_status' => 'in_progress', 'current_stage_id' => $main->id,
                'stage_queue_id' => $queue->id, 'external_item_id' => 100 + $index,
                'external_product_id' => 200 + $index,
            ]);

            return ProductionItemQueue::create(['product_id' => $product->id, 'stage_queue_id' => $queue->id, 'current_stage_id' => $main->id, 'position' => 1, 'status' => 'in_progress']);
        });

        return [$main, $next, $parallel, $items];
    }

    private function log(ProductionItemQueue $item, Stage $stage, bool $completed = false): Stage_log
    {
        return Stage_log::create(['product_id' => $item->product_id, 'production_item_queue_id' => $item->id, 'stage_id' => $stage->id, 'started_at' => now()->subMinutes(5), 'stopped_at' => $completed ? now()->subMinute() : null]);
    }

    private function payload(ProductionItemQueue $item, Stage $stage): array
    {
        return ['product_id' => $item->product_id, 'production_item_queue_id' => $item->id, 'stage_id' => $stage->id];
    }

    private function finish(ProductionItemQueue $item, Stage $stage)
    {
        return $this->postJson('/api/v1/production/products/stop', $this->payload($item, $stage));
    }

    private function visibleProductIds(Stage $stage): array
    {
        return collect($this->getJson('/api/v1/production/dashboard?stage_id='.$stage->id)->assertOk()->json('items'))->pluck('id')->all();
    }
}
