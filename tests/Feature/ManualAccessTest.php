<?php

namespace Tests\Feature;

use App\Models\User;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ManualAccessTest extends TestCase
{
    public function test_guests_cannot_read_any_manual(): void
    {
        foreach (['administracao', 'operacao', 'painel'] as $area) {
            $this->getJson("/api/v1/manual/{$area}")->assertUnauthorized();
        }
    }

    #[DataProvider('permissions')]
    public function test_manuals_are_delivered_only_to_their_allowed_roles(string $role, array $allowed): void
    {
        Sanctum::actingAs(new User(['role' => $role, 'status' => true]));

        foreach (['administracao' => 'pipeline', 'operacao' => 'producao-da-etapa', 'painel' => 'painel-da-fabrica'] as $area => $expectedTopic) {
            $response = $this->getJson("/api/v1/manual/{$area}");

            if (! in_array($area, $allowed, true)) {
                $response->assertForbidden()->assertJsonMissingPath('data');

                continue;
            }

            $response->assertOk()->assertJsonFragment(['id' => $expectedTopic]);
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
            $ids = array_column($response->json('data'), 'id');
            $this->assertSame($ids, array_unique($ids));
        }
    }

    public static function permissions(): array
    {
        return [
            ['admin', ['administracao', 'painel']],
            ['operator', ['operacao']],
            ['painel', ['painel']],
        ];
    }
}
