<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Logs;

use Illuminate\Support\Facades\DB;

use Illuminate\Support\Facades\Auth;

class LogsController extends Controller
{

    public function index(Request $request)
    {
        $perPage = $request->get('per_page', 40);

        $search = trim((string) $request->get('search', ''));

        $logsQuery = DB::table('logs')
            ->select([
                'logs.id',
                'logs.type',
                'logs.user',
                'logs.user_id',
                'logs.collaborator_id',
                'logs.collaborator_name',
                'logs.order_number',
                'logs.product_item_id',
                'logs.message',
                'logs.created_at',
            ])
            ->when($search !== '', function ($q) use ($search) {
                $like = "%{$search}%";
                $q->where(function ($qq) use ($like) {
                    $qq->where('logs.user', 'like', $like)
                        ->orWhere('logs.collaborator_name', 'like', $like)
                        ->orWhere('logs.order_number', 'like', $like)
                        ->orWhere('logs.product_item_id', 'like', $like)
                        ->orWhere('logs.message', 'like', $like);
                });
            })
            ->when($request->filled('type'), function ($q) use ($request) {
                $like = '%' . trim($request->type) . '%';
                $q->where('logs.type', 'like', $like);
            })
            ;

        $stockLogs = DB::table('stock_movements as movements')
            ->leftJoin('users', 'users.id', '=', 'movements.user_id')
            ->leftJoin('supplies', function ($join) {
                $join->on('supplies.id', '=', 'movements.item_id')->where('movements.item_type', '=', 'supply');
            })
            ->leftJoin('produtos_vhsys as products', function ($join) {
                $join->on('products.id', '=', 'movements.item_id')->where('movements.item_type', '=', 'product');
            })
            ->selectRaw("movements.id + 100000000 as id, CASE WHEN movements.movement_type IN ('entry', 'manufacturing_output') THEN 'stock_entry' WHEN movements.movement_type IN ('adjustment', 'correction') THEN 'stock_adjustment' ELSE 'stock_exit' END as type, COALESCE(users.name, 'Sistema') as user, movements.user_id, movements.collaborator_id, movements.collaborator_name, NULL as order_number, NULL as product_item_id, CONCAT(CASE WHEN movements.movement_type IN ('entry', 'manufacturing_output') THEN 'Entrada de estoque: ' WHEN movements.movement_type IN ('adjustment', 'correction') THEN 'Ajuste de estoque: ' ELSE 'Saída de estoque: ' END, COALESCE(supplies.name, products.nome, 'Item'), ' · quantidade ', movements.quantity, COALESCE(movements.note, '')) as message, movements.created_at")
            ->whereIn('movements.movement_type', ['entry', 'exit', 'adjustment', 'correction', 'manufacturing_output', 'production_consumption', 'manufacturing_input']);

        if ($request->filled('type')) {
            $type = trim((string) $request->type);
            if ($type === 'stock_entry') {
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
            $like = "%{$search}%";
            $stockLogs->where(function ($query) use ($like) {
                $query->where('supplies.name', 'like', $like)->orWhere('products.nome', 'like', $like)->orWhere('movements.note', 'like', $like)->orWhere('users.name', 'like', $like);
            });
        }

        $logs = $logsQuery->unionAll($stockLogs)->orderByDesc('created_at')->paginate($perPage);

        if (! $logs) {
            return response()->json([
                'message' => 'Vouchers não encontrado'
            ], 404);
        }

        return response()->json($logs);
    }

    public function show($id)
    {
        $user = Logs::find($id);

        if (! $user) {
            return response()->json([
                'message' => 'Voucher não encontrado'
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
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request)
    {

        $data = $request->validate([
            'type'       => 'required|in:login,create,update,activate,validate,cancel,stock_entry,stock_exit',
            'user'       => 'required|string|max:120',
            'user_id'    => 'nullable|integer',
            'voucher_id' => 'nullable|string|max:20',
            'message'    => 'nullable|string|max:500',
        ]);


        $user = Logs::create($data);

        return response()->json($user, 201);
    }


    public function logAction($type,$voucher_id = null, $message = null)
    {

        $user = Auth::user();

        $request = new \Illuminate\Http\Request([
            'type'       => $type,
            'user'       => $user->name ?? 'Desconhecido',
            'user_id'    => $user->id ?? null,
            'voucher_id' => $voucher_id ?? '--',
            'message'    => $message,
        ]);

        return $this->store($request);
    }
    
    
    

    public function logActionUser($user_id,$user_name,$type,$voucher_id = null, $message = null)
    {
        
        $request = new \Illuminate\Http\Request([
            'type'       => $type,
            'user'       => $user_name ?? 'Desconhecido',
            'user_id'    => $user_id ?? null,
            'voucher_id' => $voucher_id ?? '--',
            'message'    => $message,
        ]);
        
        return $this->store($request);
    }

}
