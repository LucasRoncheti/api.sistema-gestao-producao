<?php

namespace Tests\Feature;

use App\Models\Supply;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SupplyImageUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_replace_supply_image_without_changing_other_fields(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('supplies/old.jpg', 'old-image');
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $supply = Supply::query()->create([
            'name' => 'MDF',
            'unit_measure' => 'M2',
            'current_stock' => 10,
            'minimum_stock' => 1,
            'status' => 'active',
            'thumbnail_path' => 'supplies/old.jpg',
        ]);

        $response = $this->postJson("/api/v1/stock/supplies/{$supply->id}", [
            'thumbnail' => UploadedFile::fake()->createWithContent(
                'nova-imagem.png',
                base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true)
            ),
        ]);

        $response->assertOk()
            ->assertJsonPath('data.name', 'MDF');

        $newPath = $supply->fresh()->thumbnail_path;
        $this->assertNotSame('supplies/old.jpg', $newPath);
        Storage::disk('public')->assertExists($newPath);
        Storage::disk('public')->assertMissing('supplies/old.jpg');
    }
}
