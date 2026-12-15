<?php

namespace App\Http\Controllers\Api\V1;

use App\Helpers\LogHelper;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class UsersController extends Controller
{
    public function index(Request $request)
    {
        $perPage = $request->get('per_page', 40);
        $search = trim((string) $request->get('search', ''));

        $users = DB::table('users')
            ->select([
                'users.id',
                'users.name',
                'users.login',
                'users.role',
                'users.status',
                'users.barcode',
                'users.updates',
                'users.pin_login_enabled',
                'users.operator_route',
                'users.last_pin_login_at',
                'users.created_at',
                'users.updated_at',
            ])
            ->when($search !== '', function ($q) use ($search) {
                $like = "%{$search}%";

                $q->where(function ($qq) use ($like) {
                    $qq->where('users.name', 'like', $like)
                        ->orWhere('users.login', 'like', $like);
                });
            })
            ->when($request->filled('role'), function ($q) use ($request) {
                $q->where('users.role', trim($request->role));
            })
            ->orderByDesc('created_at')
            ->paginate($perPage);

        if ($users->isEmpty()) {
            return response()->json([
                'message' => 'Usuarios nao encontrados',
            ], 404);
        }

        return response()->json($users);
    }

    public function show(Request $request, $id)
    {
        $user = User::find($id);

        if (! $user) {
            return response()->json([
                'message' => 'User nao encontrado',
            ], 404);
        }

        $authUser = $request->user();

        if ($authUser && $authUser->role !== 'admin' && (int) $authUser->id !== (int) $user->id) {
            return response()->json(['message' => 'Acesso negado.'], 403);
        }

        return response()->json($user);
    }

    public function store(Request $request)
    {
        $loginCheck = DB::table('users')
            ->where('login', $request['login'])
            ->exists();

        if ($loginCheck) {
            return response()->json([
                'message' => 'O login ja esta cadastrado.',
            ], 409);
        }

        $data = $request->validate([
            'name' => 'required|string|min:3|max:100',
            'login' => 'required|email:rfc,dns|max:255|unique:users,login',
            'password' => 'required|string|min:4',
            'role' => 'sometimes|string|in:admin,operator,painel',
            'pin' => 'sometimes|nullable|string|min:4|max:20',
            'pin_login_enabled' => 'sometimes|boolean',
            'operator_route' => 'sometimes|nullable|string|max:120',
        ]);

        $data['barcode'] = Str::random(8);
        $data = $this->preparePinData($data);

        $user = User::create($data);
        LogHelper::log('create', null, 'Criou o usuario ' . $data['name']);

        return response()->json($user, 201);
    }

    public function update(Request $request, $id)
    {
        $user = User::find($id);

        if (! $user) {
            return response()->json(['message' => 'Registro nao encontrado.'], 404);
        }

        $authUser = $request->user();
        $requestedKeys = array_keys($request->all());
        $isOnlyReadingUpdates = ! empty($requestedKeys) && collect($requestedKeys)->every(fn ($key) => $key === 'updates');

        if ($authUser && $authUser->role !== 'admin' && ((int) $authUser->id !== (int) $user->id || ! $isOnlyReadingUpdates)) {
            return response()->json(['message' => 'Acesso negado.'], 403);
        }

        $data = $request->validate([
            'name' => 'sometimes|string|min:3|max:100',
            'login' => 'sometimes|email:rfc,dns|max:255',
            'password' => 'sometimes|string|min:4',
            'role' => 'sometimes|string|in:admin,operator,painel',
            'status' => 'sometimes|boolean',
            'updates' => 'sometimes|integer|min:0',
            'pin' => 'sometimes|nullable|string|min:4|max:20',
            'pin_login_enabled' => 'sometimes|boolean',
            'operator_route' => 'sometimes|nullable|string|max:120',
        ]);

        if (isset($data['password'])) {
            $data['password'] = bcrypt($data['password']);
        }

        $data = $this->preparePinData($data);

        $user->update($data);

        if ($isOnlyReadingUpdates) {
            return response()->json([
                'message' => 'Leitura de atualizacoes registrada com sucesso.',
                'data' => $user,
            ], 200);
        }

        if (isset($data['status'])) {
            LogHelper::log('update', null, $data['status'] === true ? 'ativou o usuario ' . $user->name : 'desativou o usuario ' . $user->name);
        } else {
            LogHelper::log('update', null, 'atualizou o usuario ' . $user->name);
        }

        return response()->json([
            'message' => 'Registro atualizado com sucesso.',
            'data' => $user,
        ], 200);
    }

    private function preparePinData(array $data): array
    {
        if (array_key_exists('pin', $data)) {
            $data['pin_hash'] = filled($data['pin']) ? Hash::make($data['pin']) : null;
            unset($data['pin']);
        }

        return $data;
    }
}
