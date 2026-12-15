<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class ApiErrorSanitizationTest extends TestCase
{
    public function test_unhandled_api_exception_does_not_expose_technical_details(): void
    {
        Route::middleware('api')->get('/api/test-error-sanitization', function (): never {
            throw new RuntimeException('SQLSTATE technical detail that must remain private');
        });

        $this->getJson('/api/test-error-sanitization')
            ->assertStatus(500)
            ->assertExactJson([
                'message' => 'Não foi possível concluir a operação. Tente novamente em alguns instantes.',
            ])
            ->assertDontSee('SQLSTATE')
            ->assertDontSee('RuntimeException');
    }
}
