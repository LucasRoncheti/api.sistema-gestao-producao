<?php

namespace App\Http\Middleware;

use App\Models\Collaborator;
use App\Models\CollaboratorSession;
use Closure;
use Illuminate\Http\Request;

class RequireCollaboratorSession
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->user()?->role === 'admin' || ! Collaborator::query()->where('active', true)->exists()) {
            return $next($request);
        }

        $token = (string) $request->header('X-Collaborator-Session');
        $session = $token === '' ? null : CollaboratorSession::query()
            ->with('collaborator')->where('token_hash', hash('sha256', $token))
            ->where('user_id', $request->user()?->id)->whereNull('revoked_at')
            ->where('expires_at', '>', now())->first();

        if (! $session || ! $session->collaborator?->active) {
            return response()->json(['message' => 'Identifique o colaborador para continuar.', 'code' => 'collaborator_session_required'], 423);
        }

        $request->attributes->set('collaborator', $session->collaborator);

        return $next($request);
    }
}
