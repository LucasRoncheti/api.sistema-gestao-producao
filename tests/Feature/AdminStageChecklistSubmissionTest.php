<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\Products;
use App\Models\Stage;
use App\Models\Stage_log;
use App\Models\StageChecklistSubmission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminStageChecklistSubmissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_view_saved_checklist_metadata(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $operator = User::factory()->create(['role' => 'operator']);
        $stage = Stage::create(['stage_key' => 'mdf', 'stage_name' => 'MDF']);
        $order = Orders::create([
            'order_id' => 'META-1',
            'client_id' => 1,
            'order_sequence' => '1002',
            'client_name' => 'Cliente',
            'order_date' => now(),
        ]);
        $product = Products::create([
            'order_id' => $order->order_id,
            'product_description' => 'Mesa MDF',
            'current_stage_id' => $stage->id,
            'external_item_id' => 992001,
        ]);
        $stageLog = Stage_log::create([
            'product_id' => $product->id,
            'stage_id' => $stage->id,
            'user_id' => $operator->id,
            'started_at' => now()->subMinutes(15),
            'stopped_at' => now()->subMinutes(5),
        ]);
        $submission = StageChecklistSubmission::create([
            'stage_log_id' => $stageLog->id,
            'product_id' => $product->id,
            'stage_id' => $stage->id,
            'user_id' => $operator->id,
            'observations' => 'Peça revisada.',
            'completed_at' => now()->subMinutes(5),
        ]);
        $submission->responses()->create([
            'description_snapshot' => 'Medidas conferidas?',
            'answer' => true,
        ]);

        Sanctum::actingAs($admin);

        $this->getJson("/api/v1/admin/stage-logs/{$stageLog->id}/checklist")
            ->assertOk()
            ->assertJsonPath('data.stage_name', 'MDF')
            ->assertJsonPath('data.operator.name', $operator->name)
            ->assertJsonPath('data.observations', 'Peça revisada.')
            ->assertJsonPath('data.responses.0.description', 'Medidas conferidas?')
            ->assertJsonPath('data.responses.0.answer', true);

        Sanctum::actingAs($operator);

        $this->getJson("/api/v1/admin/stage-logs/{$stageLog->id}/checklist")
            ->assertForbidden();
    }
}
