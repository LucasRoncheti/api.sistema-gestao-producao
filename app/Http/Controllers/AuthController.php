<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

use Illuminate\Support\Facades\Hash;
use App\Models\User;    
use App\Helpers\LogHelper;

use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    /**
     * POST/api/login
     * autentica por login + password e retorna um token sanctum
     */

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'login'     => ['required', 'string'],
            'password'  => ['required', 'string']
        ]);

        $user = User::where('login', $credentials['login'])->first();

        if (!$user || !Hash::check($credentials['password'], $user->password) ) {
            return response()->json([
                'message' => 'Credenciais inválidas.'
            ], 401);
        }

        if (!$user->status){
                 return response()->json([
                'message' => 'Usuário desativado.'
            ], 401);
        }

        $abilities = $user->role === "admin" ? ['*'] : ['vouchers:read'];

        $token = $user->createToken('access-token', $abilities)->plainTextToken;
        $cookieLifetime = config('sanctum.expiration') ?? config('session.lifetime');
        $domain = env('SESSION_DOMAIN',null);


        LogHelper::logUser($user->id, $user->name, 'login', '', 'Fez login no sistema.');

        Cookie::queue(Cookie::make(
            'access_token',     // nome do cookie
            $token,             // valor
            $cookieLifetime,
            '/',                // path
            $domain,               // domain (null no dev; em prod use .seudominio.com)
            true,              // secure (true se https)
            true,               // httpOnly
            false,              // raw
            'None'               // SameSite: 'Lax' (ou 'None' + secure=true em https cross-site)
        ));

        return response()->json([
            'token_type'   => 'Bearer',
            'access_token' => $token,
            'user'         => [
                'id'    => $user->id,
                'name'  => $user->name,
                'login' => $user->login,
                'role'  => $user->role,
                'status' => (bool) $user->status,
                'barcode' => (string) $user->barcode,
                'updates' => (int) $user->updates,
            ],
        ], 200);
    }



    public function me(Request $request)
    {
        $user = $request->user();

        if (!$user) {
     
        return response()->json(['user' => null], 200);
    
        // return response()->json(['message' => 'Unauthenticated'], 401);
    }

        return response()->json([
            'id'    => $user->id,
            'name'  => $user->name,
            'login' => $user->login,
            'role'  => $user->role,
            'status' => (bool) $user->status,
            'barcode' => (string) $user->barcode,
            'updates' => (int) $user->updates,
        ]);
    }



    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()?->delete();
        Cookie::queue(Cookie::forget('access_token'));

        return response()->json(['message' => 'Logout realizado com sucesso.']);
    }



    public function logoutAll(Request $request)
    {
        $request->user()->tokens()->delete();

        return response()->json([
            'message' => 'Todos os acessos foram revogados.'
        ]);
    }

    public function verifyPassword(Request $request)
    {

        $user = Auth::user();

        if (!$user || !Hash::check($request['password'], $user->password)) {
            return response()->json([
                'message' => 'Credenciais inválidas.'
            ], 401);
        }
        return response()->json([
            'status' => 'autenticated',
            'message' => 'Usuário autenticado com suceso'
        ], 200);
    }
}
