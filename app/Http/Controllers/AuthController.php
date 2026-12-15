<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Audit\OperatorActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

class AuthController extends Controller
{
    private const PASSWORD_LOGIN_FAILURE_MESSAGE = 'Credenciais inválidas.';

    private const PASSWORD_LOGIN_MAX_ATTEMPTS = 5;

    private const PASSWORD_LOGIN_LOCK_MINUTES = 15;

    private const OPERATOR_PIN_FAILURE_MESSAGE = 'PIN invalido ou nao autorizado';

    private const OPERATOR_PIN_MAX_ATTEMPTS = 5;

    private const OPERATOR_PIN_LOCK_MINUTES = 15;

    /**
     * POST/api/login
     * autentica por login + password e retorna um token sanctum
     */
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'login' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $normalizedLogin = mb_strtolower(trim($credentials['login']));
        $ipRateKey = $this->passwordLoginIpRateKey($request);
        $loginRateKey = $this->passwordLoginValueRateKey($normalizedLogin);

        if (RateLimiter::tooManyAttempts($ipRateKey, self::PASSWORD_LOGIN_MAX_ATTEMPTS)
            || RateLimiter::tooManyAttempts($loginRateKey, self::PASSWORD_LOGIN_MAX_ATTEMPTS)) {
            $retryAfter = max(
                RateLimiter::availableIn($ipRateKey),
                RateLimiter::availableIn($loginRateKey),
            );
            $this->logPasswordLoginAttempt($request, false, null, true);

            return response()->json([
                'message' => 'Muitas tentativas de login. Aguarde antes de tentar novamente.',
                'retry_after_seconds' => $retryAfter,
            ], 429)->header('Retry-After', (string) $retryAfter);
        }

        $user = User::whereRaw('LOWER(login) = ?', [$normalizedLogin])->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password) || ! $user->status) {
            $decaySeconds = self::PASSWORD_LOGIN_LOCK_MINUTES * 60;
            RateLimiter::hit($ipRateKey, $decaySeconds);
            RateLimiter::hit($loginRateKey, $decaySeconds);
            $this->logPasswordLoginAttempt($request, false, $user);

            $attemptsRemaining = max(0, self::PASSWORD_LOGIN_MAX_ATTEMPTS - max(
                RateLimiter::attempts($ipRateKey),
                RateLimiter::attempts($loginRateKey),
            ));
            $payload = [
                'message' => self::PASSWORD_LOGIN_FAILURE_MESSAGE,
                'attempts_remaining' => $attemptsRemaining,
            ];

            // A quinta falha já informa o bloqueio, sem exigir uma sexta tentativa.
            if ($attemptsRemaining === 0) {
                $retryAfter = max(
                    RateLimiter::availableIn($ipRateKey),
                    RateLimiter::availableIn($loginRateKey),
                );
                $payload['retry_after_seconds'] = $retryAfter;

                return response()->json($payload, 401)->header('Retry-After', (string) $retryAfter);
            }

            return response()->json($payload, 401);
        }

        RateLimiter::clear($ipRateKey);
        RateLimiter::clear($loginRateKey);
        $this->logPasswordLoginAttempt($request, true, $user);

        $abilities = $user->role === 'admin' ? ['*'] : ['factory-panel:read'];

        $token = $user->createToken('access-token', $abilities)->plainTextToken;

        app(OperatorActivityLogger::class)->record($user, 'login', 'Fez login no sistema.', type: 'login');

        $this->queueAccessTokenCookie($token);

        return response()->json([
            'token_type' => 'Bearer',
            'access_token' => $token,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'login' => $user->login,
                'role' => $user->role,
                'status' => (bool) $user->status,
                'barcode' => (string) $user->barcode,
                'updates' => (int) $user->updates,
            ],
        ], 200);
    }

    public function operatorPinLogin(Request $request)
    {
        $pin = (string) $request->input('pin', '');

        if ($pin === '') {
            $this->logOperatorPinAttempt($request, false);

            return $this->operatorPinFailureResponse();
        }

        $ipRateKey = $this->operatorPinIpRateKey($request);
        $pinRateKey = $this->operatorPinValueRateKey($pin);

        if (RateLimiter::tooManyAttempts($ipRateKey, self::OPERATOR_PIN_MAX_ATTEMPTS)
            || RateLimiter::tooManyAttempts($pinRateKey, self::OPERATOR_PIN_MAX_ATTEMPTS)) {
            $this->logOperatorPinAttempt($request, false);

            return $this->operatorPinFailureResponse();
        }

        $operators = User::query()
            ->whereIn('role', ['operator', 'painel'])
            ->where('status', true)
            ->where('pin_login_enabled', true)
            ->whereNotNull('pin_hash')
            ->get();

        foreach ($operators as $operator) {
            if (! Hash::check($pin, $operator->pin_hash)) {
                continue;
            }

            if ($operator->locked_until && $operator->locked_until->isFuture()) {
                $this->logOperatorPinAttempt($request, false, $operator);

                return $this->operatorPinFailureResponse();
            }

            RateLimiter::clear($ipRateKey);
            RateLimiter::clear($pinRateKey);

            $operator->forceFill([
                'last_pin_login_at' => now(),
                'pin_failed_attempts' => 0,
                'locked_until' => null,
            ])->save();

            $abilities = ['factory-panel:read'];
            $token = $operator->createToken('access-token', $abilities)->plainTextToken;

            $this->queueAccessTokenCookie($token);
            $this->logOperatorPinAttempt($request, true, $operator);
            app(OperatorActivityLogger::class)->record($operator, 'login', 'Fez login por PIN no sistema.', type: 'login');

            $operatorRoute = $operator->operator_route
                ?: ($operator->role === 'painel' ? '/painel-fabrica' : '/dashboardOperator');

            return response()->json([
                'success' => true,
                'operator' => [
                    'id' => $operator->id,
                    'name' => $operator->name,
                    'login' => $operator->login,
                    'role' => $operator->role,
                    'operator_route' => $operatorRoute,
                ],
                'destination_route' => $operatorRoute,
            ], 200);
        }

        RateLimiter::hit($ipRateKey, self::OPERATOR_PIN_LOCK_MINUTES * 60);
        RateLimiter::hit($pinRateKey, self::OPERATOR_PIN_LOCK_MINUTES * 60);
        $this->logOperatorPinAttempt($request, false);

        return $this->operatorPinFailureResponse();
    }

    public function me(Request $request)
    {
        $user = $request->user();

        if (! $user) {

            return response()->json(['user' => null], 200);

            // return response()->json(['message' => 'Unauthenticated'], 401);
        }

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'login' => $user->login,
            'role' => $user->role,
            'status' => (bool) $user->status,
            'barcode' => (string) $user->barcode,
            'updates' => (int) $user->updates,
            'operator_route' => $user->operator_route,
        ]);
    }

    public function logout(Request $request)
    {
        app(OperatorActivityLogger::class)->record($request->user(), 'logout', 'Saiu do sistema.');
        $request->user()->currentAccessToken()?->delete();
        Cookie::queue(Cookie::forget('access_token'));

        return response()->json(['message' => 'Logout realizado com sucesso.']);
    }

    public function logoutAll(Request $request)
    {
        $request->user()->tokens()->delete();

        return response()->json([
            'message' => 'Todos os acessos foram revogados.',
        ]);
    }

    public function verifyPassword(Request $request)
    {

        $user = Auth::user();

        if (! $user || ! Hash::check($request['password'], $user->password)) {
            return response()->json([
                'message' => 'Credenciais inválidas.',
            ], 401);
        }

        return response()->json([
            'status' => 'autenticated',
            'message' => 'Usuário autenticado com suceso',
        ], 200);
    }

    private function queueAccessTokenCookie(string $token): void
    {
        $cookieLifetime = config('sanctum.expiration') ?? config('session.lifetime');
        $domain = env('SESSION_DOMAIN', null);

        Cookie::queue(Cookie::make(
            'access_token',
            $token,
            $cookieLifetime,
            '/',
            $domain,
            true,
            true,
            false,
            'None'
        ));
    }

    private function operatorPinFailureResponse()
    {
        return response()->json([
            'success' => false,
            'message' => self::OPERATOR_PIN_FAILURE_MESSAGE,
        ], 401);
    }

    private function passwordLoginIpRateKey(Request $request): string
    {
        return 'password-login:ip:'.($request->ip() ?: 'unknown');
    }

    private function passwordLoginValueRateKey(string $login): string
    {
        return 'password-login:user:'.hash_hmac('sha256', $login, (string) config('app.key'));
    }

    private function logPasswordLoginAttempt(Request $request, bool $success, ?User $user = null, bool $blocked = false): void
    {
        Log::info('password_login_attempt', [
            'success' => $success,
            'blocked' => $blocked,
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'user_id' => $user?->id,
        ]);
    }

    private function operatorPinIpRateKey(Request $request): string
    {
        return 'operator-pin-login:ip:'.($request->ip() ?: 'unknown');
    }

    private function operatorPinValueRateKey(string $pin): string
    {
        return 'operator-pin-login:pin:'.hash_hmac('sha256', $pin, (string) config('app.key'));
    }

    private function logOperatorPinAttempt(Request $request, bool $success, ?User $operator = null): void
    {
        Log::info('operator_pin_login_attempt', [
            'success' => $success,
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'operator_id' => $operator?->id,
        ]);
    }
}
