<?php

namespace Tests\Feature;

use App\Models\Stage;
use Database\Seeders\StageChecklistItemsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StageChecklistItemsSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_reuses_equivalent_stages_and_is_idempotent(): void
    {
        foreach ([
            ['stage_key' => 'costura', 'stage_name' => 'Costura'],
            ['stage_key' => 'marcenaria', 'stage_name' => 'Marcenaria'],
            ['stage_key' => 'espumaria', 'stage_name' => 'Espumaria'],
            ['stage_key' => 'tapecaria', 'stage_name' => 'Tapeçaria'],
            ['stage_key' => 'embalagem', 'stage_name' => 'Embalagem'],
            ['stage_key' => 'MDF', 'stage_name' => 'MDF'],
        ] as $stage) {
            Stage::create($stage);
        }

        $this->seed(StageChecklistItemsSeeder::class);
        $this->seed(StageChecklistItemsSeeder::class);

        $this->assertDatabaseCount('stages', 6);
        $this->assertDatabaseCount('stage_checklist_items', 40);
        $this->assertSame(7, Stage::where('stage_key', 'costura')->firstOrFail()->checklistItems()->count());
        $this->assertSame(7, Stage::where('stage_key', 'marcenaria')->firstOrFail()->checklistItems()->count());
        $this->assertSame(6, Stage::where('stage_key', 'espumaria')->firstOrFail()->checklistItems()->count());
        $this->assertSame(6, Stage::where('stage_key', 'tapecaria')->firstOrFail()->checklistItems()->count());
        $this->assertSame(6, Stage::where('stage_key', 'embalagem')->firstOrFail()->checklistItems()->count());
        $this->assertSame(8, Stage::where('stage_key', 'MDF')->firstOrFail()->checklistItems()->count());
    }
}
