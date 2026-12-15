<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Logs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LogsController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:10', 'max:100'],
            'search' => ['nullable', 'string', 'max:160'],
            'type' => ['nullable', 'string', 'max:60'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 40);
        $search = trim((string) ($validated['search'] ?? ''));
        $searchValue = trim((string) preg_replace(
            '/^(?:usu[aá]rio|login|assinatura|colaborador|pedido|cliente|item|etapa|c[oó]digo|registro)(?:\s+id)?\s*[#:]?\s*/iu',
            '',
            $search,
        ));
        $searchValue = $searchValue !== '' ? $searchValue : $search;
        $type = trim((string) ($validated['type'] ?? ''));
        $productionEvents = [
            'task_started', 'task_paused', 'task_resumed', 'task_finished', 'task_returned',
            'general_pause_started', 'general_pause_finished', 'new_order_acknowledged', 'new_order_tv_snoozed',
        ];
        $communicationEvents = [
            'admin_message_sent', 'operator_notification_sent', 'admin_notification_responded',
        ];
        $accessEvents = ['login', 'logout', 'collaborator_authenticated', 'collaborator_session_closed'];
        $eventLabels = [
            'login' => 'Login no sistema',
            'logout' => 'Saída do sistema',
            'collaborator_authenticated' => 'Assinatura identificada',
            'collaborator_session_closed' => 'Assinatura encerrada',
            'task_started' => 'Tarefa iniciada',
            'task_paused' => 'Tarefa pausada',
            'task_resumed' => 'Tarefa retomada',
            'task_finished' => 'Tarefa finalizada',
            'task_returned' => 'Etapa retornada',
            'general_pause_started' => 'Pausa geral iniciada',
            'general_pause_finished' => 'Pausa geral encerrada',
            'admin_message_sent' => 'Mensagem ao administrador',
            'operator_notification_sent' => 'Comunicado aos operadores',
            'admin_notification_responded' => 'Resposta a comunicado',
            'new_order_acknowledged' => 'Ciência de novo pedido',
            'new_order_tv_snoozed' => 'Aviso da TV adiado',
        ];
        $normalizedSearch = Str::of($search)->ascii()->lower()->toString();
        $matchedEventKeys = array_keys(array_filter(
            $eventLabels,
            fn (string $label): bool => $normalizedSearch !== ''
                && str_contains(Str::of($label)->ascii()->lower()->toString(), $normalizedSearch),
        ));

        $logsQuery = DB::table('logs')
            ->leftJoin('users as log_users', 'log_users.id', '=', 'logs.user_id')
            ->leftJoin('collaborators as log_collaborators', 'log_collaborators.id', '=', 'logs.collaborator_id')
            ->leftJoin('stages as log_stages', 'log_stages.id', '=', 'logs.stage_id')
            ->leftJoin('orders as log_orders', function ($join) {
                $join->on('log_orders.id', '=', 'logs.order_record_id')
                    ->orOn(function ($query) {
                        $query->whereNull('logs.order_record_id')
                            ->on('log_orders.order_id', '=', 'logs.order_number');
                    });
            })
            ->leftJoin('products as log_products', 'log_products.id', '=', 'logs.product_item_id')
            ->leftJoin('orders as product_orders', 'product_orders.order_id', '=', 'log_products.order_id')
            ->select([
                'logs.id',
                'logs.type',
                'logs.event_key',
                'logs.user',
                'logs.user_id',
                'log_users.login as user_login',
                'logs.collaborator_id',
                DB::raw('COALESCE(logs.collaborator_name, log_collaborators.name) as collaborator_name'),
                'logs.stage_id',
                DB::raw('COALESCE(logs.stage_name, log_stages.stage_name) as stage_name'),
                'logs.order_record_id',
                DB::raw('COALESCE(logs.order_number, log_orders.order_id, product_orders.order_id, log_products.order_id) as order_number'),
                DB::raw('COALESCE(logs.order_sequence, log_orders.order_sequence, product_orders.order_sequence) as order_sequence'),
                DB::raw('COALESCE(logs.client_name, log_orders.client_name, product_orders.client_name) as client_name'),
                'logs.product_item_id',
                DB::raw('COALESCE(logs.product_name, log_products.product_description) as product_name'),
                'logs.message',
                'logs.created_at',
            ])
            ->when($search !== '', function ($q) use ($matchedEventKeys, $searchValue) {
                $like = "%{$searchValue}%";
                $q->where(function ($qq) use ($like, $matchedEventKeys) {
                    $qq->where('logs.user', 'like', $like)
                        ->orWhere('log_users.login', 'like', $like)
                        ->orWhere('logs.user_id', 'like', $like)
                        ->orWhere('logs.event_key', 'like', $like)
                        ->orWhere('logs.type', 'like', $like)
                        ->orWhere('logs.collaborator_name', 'like', $like)
                        ->orWhere('log_collaborators.name', 'like', $like)
                        ->orWhere('logs.collaborator_id', 'like', $like)
                        ->orWhere('logs.stage_name', 'like', $like)
                        ->orWhere('log_stages.stage_name', 'like', $like)
                        ->orWhere('logs.stage_id', 'like', $like)
                        ->orWhere('logs.order_number', 'like', $like)
                        ->orWhere('logs.order_sequence', 'like', $like)
                        ->orWhere('logs.client_name', 'like', $like)
                        ->orWhere('log_orders.order_id', 'like', $like)
                        ->orWhere('log_orders.order_sequence', 'like', $like)
                        ->orWhere('log_orders.client_name', 'like', $like)
                        ->orWhere('product_orders.order_id', 'like', $like)
                        ->orWhere('product_orders.order_sequence', 'like', $like)
                        ->orWhere('product_orders.client_name', 'like', $like)
                        ->orWhere('logs.order_record_id', 'like', $like)
                        ->orWhere('logs.product_item_id', 'like', $like)
                        ->orWhere('logs.product_name', 'like', $like)
                        ->orWhere('log_products.product_description', 'like', $like)
                        ->orWhere('logs.message', 'like', $like);

                    if ($matchedEventKeys !== []) {
                        $qq->orWhereIn('logs.event_key', $matchedEventKeys);
                    }
                });
            });

        if ($type === 'access') {
            $logsQuery->where(function ($query) use ($accessEvents) {
                $query->where('logs.type', 'login')->orWhereIn('logs.event_key', $accessEvents);
            });
        } elseif ($type === 'production') {
            $logsQuery->where(function ($query) use ($productionEvents) {
                $query->whereIn('logs.event_key', $productionEvents)
                    ->orWhere(function ($legacy) {
                        $legacy->where('logs.type', 'update')->whereNull('logs.event_key');
                    });
            });
        } elseif ($type === 'communication') {
            $logsQuery->whereIn('logs.event_key', $communicationEvents);
        } elseif ($type === 'records') {
            $logsQuery->whereIn('logs.type', ['create', 'activate', 'cancel', 'validate']);
        } elseif ($type === 'stock') {
            $logsQuery->whereRaw('1 = 0');
        } elseif ($type !== '') {
            $logsQuery->where('logs.type', 'like', "%{$type}%");
        }

        $stockLogs = DB::table('stock_movements as movements')
            ->leftJoin('users', 'users.id', '=', 'movements.user_id')
            ->leftJoin('collaborators as movement_collaborators', 'movement_collaborators.id', '=', 'movements.collaborator_id')
            ->leftJoin('supplies', function ($join) {
                $join->on('supplies.id', '=', 'movements.item_id')->where('movements.item_type', '=', 'supply');
            })
            ->leftJoin('produtos_vhsys as products', function ($join) {
                $join->on('products.id', '=', 'movements.item_id')->where('movements.item_type', '=', 'product');
            })
            ->selectRaw("movements.id + 100000000 as id, CASE WHEN movements.movement_type IN ('entry', 'manufacturing_output') THEN 'stock_entry' WHEN movements.movement_type IN ('adjustment', 'correction') THEN 'stock_adjustment' ELSE 'stock_exit' END as type, NULL as event_key, COALESCE(users.name, 'Sistema') as user, movements.user_id, users.login as user_login, movements.collaborator_id, COALESCE(movements.collaborator_name, movement_collaborators.name) as collaborator_name, NULL as stage_id, NULL as stage_name, NULL as order_record_id, NULL as order_number, NULL as order_sequence, NULL as client_name, movements.item_id as product_item_id, COALESCE(supplies.name, products.nome, 'Item de estoque') as product_name, CONCAT(CASE WHEN movements.movement_type IN ('entry', 'manufacturing_output') THEN 'Entrada de estoque: ' WHEN movements.movement_type IN ('adjustment', 'correction') THEN 'Ajuste de estoque: ' ELSE 'Saída de estoque: ' END, COALESCE(supplies.name, products.nome, 'Item'), ' · quantidade ', movements.quantity, COALESCE(movements.note, '')) as message, movements.created_at")
            ->whereIn('movements.movement_type', ['entry', 'exit', 'adjustment', 'correction', 'manufacturing_output', 'production_consumption', 'manufacturing_input']);

        if ($type !== '') {
            if ($type === 'stock') {
                // Todos os movimentos de estoque permanecem na consulta.
            } elseif ($type === 'stock_entry') {
                $stockLogs->whereIn('movements.movement_type', ['entry', 'manufacturing_output']);
            } elseif ($type === 'stock_exit') {
                $stockLogs->whereIn('movements.movement_type', ['exit', 'production_consumption', 'manufacturing_input']);
            } elseif ($type === 'stock_adjustment') {
                $stockLogs->whereIn('movements.movement_type', ['adjustment', 'correction']);
            } else {
                $stockLogs->whereRaw('1 = 0');
            }
        }

        if ($search !== '') {
            $like = "%{$searchValue}%";
            $stockLogs->where(function ($query) use ($like) {
                $query->where('supplies.name', 'like', $like)
                    ->orWhere('products.nome', 'like', $like)
                    ->orWhere('movements.item_id', 'like', $like)
                    ->orWhere('movements.id', 'like', $like)
                    ->orWhere('movements.movement_type', 'like', $like)
                    ->orWhere('movements.note', 'like', $like)
                    ->orWhere('users.name', 'like', $like)
                    ->orWhere('users.login', 'like', $like)
                    ->orWhere('movements.collaborator_name', 'like', $like)
                    ->orWhere('movement_collaborators.name', 'like', $like);
            });
        }

        $logs = $logsQuery->unionAll($stockLogs)->orderByDesc('created_at')->paginate($perPage);

        return response()->json($logs);
    }

    public function show($id)
    {
        $user = Logs::find($id);

        if (! $user) {
            return response()->json([
                'message' => 'Voucher não encontrado',
            ], 404);
        }

        return response()->json($user);
    }

    /**
     * Armazena um novo registro de log no sistema.
     *
     *
     *  - type: string  [login|criacao|liberacao|validacao|cancelamento]
     *  - user: string  Nome do usuário que executou a ação
     *  - user_id: int|null  ID do usuário (opcional)
     *  - voucher_id: string|null  ID do voucher relacionado (opcional)
     *  - message: string|null  Mensagem descritiva do log (opcional)
     *
     * @return JsonResponse
     */
    public function store(Request $request)
    {

        $data = $request->validate([
            'type' => 'required|in:login,create,update,activate,validate,cancel,stock_entry,stock_exit',
            'user' => 'required|string|max:120',
            'user_id' => 'nullable|integer',
            'voucher_id' => 'nullable|string|max:20',
            'message' => 'nullable|string|max:500',
        ]);

        $user = Logs::create($data);

        return response()->json($user, 201);
    }

    public function logAction($type, $voucher_id = null, $message = null)
    {

        $user = Auth::user();

        $request = new Request([
            'type' => $type,
            'user' => $user->name ?? 'Desconhecido',
            'user_id' => $user->id ?? null,
            'voucher_id' => $voucher_id ?? '--',
            'message' => $message,
        ]);

        return $this->store($request);
    }

    public function logActionUser($user_id, $user_name, $type, $voucher_id = null, $message = null)
    {

        $request = new Request([
            'type' => $type,
            'user' => $user_name ?? 'Desconhecido',
            'user_id' => $user_id ?? null,
            'voucher_id' => $voucher_id ?? '--',
            'message' => $message,
        ]);

        return $this->store($request);
    }
}
