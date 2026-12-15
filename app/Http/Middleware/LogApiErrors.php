<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class LogApiErrors
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            $response = $next($request);

            if ($response->getStatusCode() >= 400) {
                Log::warning('Resposta de erro da API.', [
                    'status' => $response->getStatusCode(),
                    'method' => $request->method(),
                    'path' => $request->path(),
                    'user_id' => $request->user()?->id,
                ]);
            }

            return $response;
        } catch (Throwable $exception) {
            Log::error('Exceção na API.', [
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
                'method' => $request->method(),
                'path' => $request->path(),
                'user_id' => $request->user()?->id,
            ]);

            throw $exception;
        }
    }
}
