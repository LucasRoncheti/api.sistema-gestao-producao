<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SupportWidgetController extends Controller
{
    public function identity(Request $request): JsonResponse
    {
        $secret = trim((string) config('services.support_widget.identity_secret'));

        if ($secret === '') {
            return response()->json([
                'ok' => false,
                'message' => 'WIDGET_USER_IDENTITY_SECRET nao configurado.',
            ], 500);
        }

        /** @var User $user */
        $user = $request->user();
        $identity = $this->canonicalUserIdentity($user);
        $payload = json_encode($identity, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return response()->json([
            'ok' => true,
            'user' => $identity,
            'user_signature' => hash_hmac('sha256', $payload, $secret),
        ]);
    }

    public function users(Request $request): JsonResponse
    {
        $configuredToken = trim((string) config('services.support_widget.support_api_token'));

        if ($configuredToken === '' || in_array(strtolower($configuredToken), ['changeme', 'placeholder', 'token'], true)) {
            return response()->json([
                'ok' => false,
                'message' => 'SUPPORT_API_TOKEN nao configurado.',
            ], 500);
        }

        $receivedToken = $this->extractSupportToken($request);

        if ($receivedToken === '' || ! hash_equals($configuredToken, $receivedToken)) {
            return response()->json([
                'ok' => false,
                'message' => 'Token de suporte invalido.',
            ], 401);
        }

        $users = User::query()
            ->select(['id', 'name', 'login'])
            ->where('status', true)
            ->orderBy('name')
            ->get()
            ->filter(fn (User $user) => filter_var((string) $user->login, FILTER_VALIDATE_EMAIL))
            ->map(fn (User $user) => [
                'id' => (string) $user->id,
                'nome' => (string) $user->name,
                'email' => (string) $user->login,
            ])
            ->values();

        return response()->json([
            'ok' => true,
            'data' => [
                'users' => $users,
                'count' => $users->count(),
            ],
        ]);
    }

    private function canonicalUserIdentity(User $user): array
    {
        $login = (string) $user->login;
        $email = filter_var($login, FILTER_VALIDATE_EMAIL) ? $login : '';

        return [
            'id' => $this->limit((string) $user->id, 120),
            'name' => $this->limit((string) $user->name, 120),
            'email' => $this->limit($email, 180),
            'login' => $this->limit($login, 180),
            'phone' => '',
            'role' => $this->limit((string) $user->role, 80),
            'company' => $this->limit((string) config('services.support_widget.system_name'), 180),
            'issued_at' => now()->timestamp,
        ];
    }

    private function extractSupportToken(Request $request): string
    {
        $authorization = (string) $request->header('Authorization', '');

        if (preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches)) {
            return trim($matches[1]);
        }

        return trim((string) $request->header('X-Support-Api-Token', ''));
    }

    private function limit(string $value, int $length): string
    {
        return mb_substr(trim($value), 0, $length);
    }
}
