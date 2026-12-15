<?php

namespace Tests\Feature;

use App\Models\Stage;
use App\Models\StageChecklistItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StageChecklistTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_manage_stage_checklist(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $stage = Stage::create([
            'stage_key' => 'packing',
            'stage_name' => 'Embalagem',
        ]);

        $created = $this->postJson("/api/v1/stages/{$stage->id}/checklist-items", [
            'description' => 'Conferir acabamento',
        ])->assertCreated()
            ->assertJsonPath('data.description', 'Conferir acabamento')
            ->assertJsonPath('data.is_checked', false);

        $itemId = $created->json('data.id');

        $this->patchJson("/api/v1/stages/{$stage->id}/checklist-items/{$itemId}/check", [
            'is_checked' => true,
        ])->assertOk()
            ->assertJsonPath('data.is_checked', true);

        $this->getJson('/api/v1/stages')
            ->assertOk()
            ->assertJsonPath('data.0.checklist_items.0.description', 'Conferir acabamento')
            ->assertJsonPath('data.0.checklist_items.0.is_checked', true);

        $this->deleteJson("/api/v1/stages/{$stage->id}/checklist-items/{$itemId}")
            ->assertOk();

        $this->assertDatabaseMissing('stage_checklist_items', ['id' => $itemId]);
    }

    public function test_non_admin_cannot_change_stage_checklist(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'operator']));
        $stage = Stage::create([
            'stage_key' => 'cut',
            'stage_name' => 'Corte',
        ]);

        $this->postJson("/api/v1/stages/{$stage->id}/checklist-items", [
            'description' => 'Conferir medida',
        ])->assertForbidden();
    }

    public function test_item_from_another_stage_cannot_be_changed(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $stage = Stage::create(['stage_key' => 'cut', 'stage_name' => 'Corte']);
        $otherStage = Stage::create(['stage_key' => 'paint', 'stage_name' => 'Pintura']);
        $item = StageChecklistItem::create([
            'stage_id' => $otherStage->id,
            'description' => 'Conferir tinta',
            'position' => 1,
        ]);

        $this->patchJson("/api/v1/stages/{$stage->id}/checklist-items/{$item->id}/check", [
            'is_checked' => true,
        ])->assertNotFound();
    }
}
