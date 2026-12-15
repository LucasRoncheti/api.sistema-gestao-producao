<?php

use App\Http\Middleware\AddQueuedCookiesToResponse;
use App\Http\Middleware\BearerFromCookie;
use App\Http\Middleware\EncryptCookies;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\EnsureStockManagement;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\LogApiErrors;
use App\Http\Middleware\RequireCollaboratorSession;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',

    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(append: [LogApiErrors::class]);

        $middleware->api(prepend: [

            EncryptCookies::class,
            BearerFromCookie::class,
        ]);

        $middleware->api(append: [
            AddQueuedCookiesToResponse::class,
        ]);

        $middleware->alias([
            'isAdmin' => EnsureUserIsAdmin::class,
        ]);

        $middleware->alias([
            'role' => EnsureRole::class,
            'stock.manage' => EnsureStockManagement::class,
            'collaborator.session' => RequireCollaboratorSession::class,
        ]);

    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->respond(function (Response $response): Response {
            if ($response->getStatusCode() >= 500 && request()->is('api/*')) {
                return response()->json([
                    'message' => 'Não foi possível concluir a operação. Tente novamente em alguns instantes.',
                ], $response->getStatusCode());
            }

            return $response;
        });
    })->create();
