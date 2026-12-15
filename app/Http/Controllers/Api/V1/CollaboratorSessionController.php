<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Collaborator;
use App\Models\CollaboratorSession;
use App\Services\Audit\OperatorActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class CollaboratorSessionController extends Controller
{
    public function status()
    {
        return response()->json(['required' => Collaborator::query()->where('active', true)->exists()]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'pattern' => ['required', 'string', 'regex:/^(?!.*(.).*\\1)[1-9]{4,9}$/'],
            'stage_id' => ['nullable', 'integer', 'exists:stages,id'],
        ]);
        $collaborator = Collaborator::query()->where('active', true)->get()
            ->first(fn ($item) => Hash::check($data['pattern'], $item->pattern_hash));

        if (! $collaborator) {
            return response()->json(['message' => 'Padrão não reconhecido.'], 422);
        }

        $stage = isset($data['stage_id'])
            ? $request->user()->stages()->whereKey((int) $data['stage_id'])->first()
            : null;
        if (isset($data['stage_id']) && ! $stage) {
            return response()->json(['message' => 'A etapa informada não pertence ao operador autenticado.'], 403);
        }

        $token = Str::random(64);
        $session = DB::transaction(function () use ($request, $collaborator, $stage, $token) {
            CollaboratorSession::query()
                ->where('user_id', $request->user()->id)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);
            $session = CollaboratorSession::create([
                'collaborator_id' => $collaborator->id, 'user_id' => $request->user()->id,
                'token_hash' => hash('sha256', $token), 'expires_at' => now()->addMinutes(5),
            ]);

            app(OperatorActivityLogger::class)->record(
                $request->user(),
                'collaborator_authenticated',
                'Identificou o colaborador por padrão.',
                stage: $stage,
                collaborator: $collaborator,
            );

            return $session;
        });

        return response()->json(['token' => $token, 'collaborator' => $collaborator, 'expires_at' => $session->expires_at->toISOString()]);
    }

    public function destroy(Request $request)
    {
        $token = (string) $request->header('X-Collaborator-Session');
        if ($token !== '') {
            $session = CollaboratorSession::query()
                ->with('collaborator')
                ->where('user_id', $request->user()->id)
                ->where('token_hash', hash('sha256', $token))
                ->first();

            if ($session) {
                $session->update(['revoked_at' => now()]);
                app(OperatorActivityLogger::class)->record(
                    $request->user(),
                    'collaborator_session_closed',
                    'Encerrou a identificação do colaborador.',
                    collaborator: $session->collaborator,
                );
            }
        }

        return response()->noContent();
    }
}
