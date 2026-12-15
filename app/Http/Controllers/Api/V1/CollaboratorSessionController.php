<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Collaborator;
use App\Models\CollaboratorSession;
use Illuminate\Http\Request;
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
        $data = $request->validate(['pattern' => ['required', 'string', 'regex:/^(?!.*(.).*\\1)[1-9]{4,9}$/']]);
        $collaborator = Collaborator::query()->where('active', true)->get()
            ->first(fn ($item) => Hash::check($data['pattern'], $item->pattern_hash));

        if (! $collaborator) {
            return response()->json(['message' => 'Padrão não reconhecido.'], 422);
        }

        CollaboratorSession::query()->where('user_id', $request->user()->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $token = Str::random(64);
        $session = CollaboratorSession::create([
            'collaborator_id' => $collaborator->id, 'user_id' => $request->user()->id,
            'token_hash' => hash('sha256', $token), 'expires_at' => now()->addMinutes(5),
        ]);

        return response()->json(['token' => $token, 'collaborator' => $collaborator, 'expires_at' => $session->expires_at->toISOString()]);
    }

    public function destroy(Request $request)
    {
        $token = (string) $request->header('X-Collaborator-Session');
        if ($token !== '') {
            CollaboratorSession::query()->where('user_id', $request->user()->id)->where('token_hash', hash('sha256', $token))->update(['revoked_at' => now()]);
        }

        return response()->noContent();
    }
}
