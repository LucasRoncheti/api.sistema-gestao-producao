<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsAdmin
{
    /**
     * Permite acesso apenas para usuários com role = 'admin'.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Garantir que está autenticado via Sanctum
        if (! $user) {
            return response()->json(['message' => 'Não autenticado.'], 401);
        }

        // Checar o papel
        if ($user->role !== 'admin') {
            return response()->json(['message' => 'Acesso restrito a administradores.'], 403);
        }

        return $next($request);
    }
}
