<?php

namespace App\Http\Controllers\Api\V1;

use App\Helpers\LogHelper;
use App\Http\Controllers\Controller;
use App\Models\ProdutoVhsys;
use App\Models\Supply;
use App\Services\Stock\CatalogCloneService;
use App\Services\Stock\StockManufacturingQuantityService;
use App\Services\Vhsys\ProdutosVhsysSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProdutosVhsysController extends Controller
{
    public function show(Request $request, ProdutoVhsys $produto): JsonResponse
    {
        return response()->json(['status' => 'success', 'message' => 'Produto recuperado.', 'data' => $this->formatForUser($produto, $request)]);
    }

    public function index(Request $request, StockManufacturingQuantityService $manufacturingQuantityService): JsonResponse
    {
        $busca = trim((string) $request->query('search', $request->query('busca', '')));
        $perPage = min(max((int) $request->query('per_page', 30), 1), 100);

        // Query builder usa prepared statements e mantem busca restrita a nome/codigo.
        $authenticatedUser = auth('sanctum')->user();
        $userId = $authenticatedUser?->id;
        $usageTotals = DB::table('products')
            ->select('external_product_id')
            ->selectRaw('COALESCE(SUM(COALESCE(product_quantity, 1)), 0) as orders_usage_count')
            ->whereNotNull('external_product_id')
            ->groupBy('external_product_id');
        $produtos = ProdutoVhsys::query()
            ->with(['variations' => fn ($query) => $query->where('status', 'active')->orderByDesc('is_default')->orderBy('name')])
            ->select('produtos_vhsys.*')
            ->selectRaw('COALESCE(product_usage.orders_usage_count, 0) as orders_usage_count')
            ->selectRaw($userId ? 'CASE WHEN stock_favorites.id IS NULL THEN 0 ELSE 1 END as is_favorite' : '0 as is_favorite')
            ->leftJoinSub($usageTotals, 'product_usage', 'product_usage.external_product_id', '=', 'produtos_vhsys.id_vhsys')
            ->when($userId, fn ($query) => $query->leftJoin('stock_favorites', function ($join) use ($userId) {
                $join->on('stock_favorites.item_id', '=', 'produtos_vhsys.id')
                    ->where('stock_favorites.item_type', 'product')
                    ->where('stock_favorites.user_id', $userId);
            }))
            ->where('stock_type', 'product')
            ->orderByDesc('is_favorite')
            ->when($busca !== '', function ($query) use ($busca) {
                $query->where(function ($innerQuery) use ($busca) {
                    $innerQuery
                        ->where('nome', 'like', '%'.$busca.'%')
                        ->orWhere('codigo', 'like', '%'.$busca.'%');

                    if (is_numeric($busca)) {
                        $innerQuery->orWhere('id_vhsys', (int) $busca);
                    }
                });
            })
            ->orderByDesc('orders_usage_count')
            ->orderBy('nome')
            ->paginate($perPage);

        $manufacturingQuantities = $manufacturingQuantityService->productQuantities(
            $produtos->getCollection()->pluck('id_vhsys')->all()
        );
        $produtos->getCollection()->transform(function (ProdutoVhsys $produto) use ($manufacturingQuantities, $authenticatedUser) {
            $produto->setAttribute('manufacturing_quantity', $manufacturingQuantities[(int) $produto->id_vhsys] ?? 0);

            if ($authenticatedUser?->role !== 'admin') {
                return [
                    'id' => $produto->id,
                    'id_vhsys' => $produto->id_vhsys,
                    'nome' => $produto->nome,
                    'descricao' => $produto->descricao,
                    'estoque_informado' => $produto->estoque_informado,
                    'ativo' => $produto->ativo,
                    'manufacturing_quantity' => $produto->manufacturing_quantity,
                    'variations' => $produto->variations->map(fn ($variation) => [
                        'id' => $variation->id,
                        'name' => $variation->name,
                        'current_stock' => $variation->current_stock,
                        'status' => $variation->status,
                        'is_default' => $variation->is_default,
                    ])->values(),
                ];
            }

            return $produto;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Produtos VHSYS recuperados com sucesso.',
            'data' => $produtos->items(),
            'meta' => [
                'current_page' => $produtos->currentPage(),
                'last_page' => $produtos->lastPage(),
                'per_page' => $produtos->perPage(),
                'total' => $produtos->total(),
                'search' => $busca,
                'ultima_sincronizacao' => ProdutoVhsys::query()->max('sincronizado_em'),
            ],
        ]);
    }

    private function withoutPriceFields(array $data): array
    {
        $priceKeys = ['preco_produto', 'valor_produto', 'valor_custo_produto', 'preco_venda', 'preco_custo'];

        foreach ($data as $key => $value) {
            if (in_array(strtolower((string) $key), $priceKeys, true)) {
                unset($data[$key]);
            } elseif (is_array($value)) {
                $data[$key] = $this->withoutPriceFields($value);
            }
        }

        return $data;
    }

    public function store(Request $request, ProdutosVhsysSyncService $syncService): JsonResponse
    {
        $validated = $request->validate([
            'desc_produto' => ['required', 'string', 'max:255'],
            'cod_produto' => ['nullable', 'string', 'max:100'],
            'marca_produto' => ['nullable', 'string', 'max:100'],
            'unidade_produto' => ['required', 'string', 'max:20'],
            'estoque_produto' => ['nullable', 'numeric', 'min:0'],
            'minimo_produto' => ['nullable', 'numeric', 'min:0'],
            'maximo_produto' => ['nullable', 'numeric', 'min:0'],
            'valor_produto' => ['nullable', 'numeric', 'min:0'],
            'valor_custo_produto' => ['nullable', 'numeric', 'min:0'],
            'descricao_produto' => ['nullable', 'string', 'max:5000'],
            'tipo_produto' => ['nullable', 'string', 'max:50'],
            'status_produto' => ['required', 'in:Ativo,Inativo'],
            'foto_produto' => ['nullable', 'string', 'max:2000000'],
        ]);
        $validated = $this->withoutWritablePrices($validated, $request);

        try {
            $produto = $syncService->criarProduto($validated);
            LogHelper::log('create', null, "Criou o produto {$produto->nome}.");

            return response()->json(['status' => 'success', 'message' => 'Produto criado no VHSYS.', 'data' => $this->formatForUser($produto, $request)], 201);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json(['status' => 'error', 'message' => 'Não foi possível criar o produto no VHSYS.'], 502);
        }
    }

    public function clone(Request $request, ProdutoVhsys $produto, CatalogCloneService $cloneService): JsonResponse
    {
        abort_if($produto->stock_type !== 'product', 422, 'Este registro não é mais um produto do estoque.');
        $data = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $name = trim($data['name']);

        if (ProdutoVhsys::withTrashed()->whereRaw('LOWER(nome) = ?', [mb_strtolower($name)])->exists()) {
            throw ValidationException::withMessages(['name' => 'Já existe um produto com esse nome.']);
        }

        try {
            $clone = $cloneService->cloneProduct($produto, $name);
            LogHelper::log('create', null, "Copiou o produto {$produto->nome} como {$clone->nome}, incluindo variações e composições.");

            return response()->json([
                'status' => 'success',
                'message' => 'Produto copiado no VHSYS com variações e composições.',
                'data' => $this->formatForUser($clone, $request),
            ], 201);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json([
                'status' => 'error',
                'message' => 'Não foi possível copiar o produto no VHSYS. Tente novamente.',
            ], 502);
        }
    }

    public function convertToSupply(Request $request, ProdutoVhsys $produto): JsonResponse
    {
        $data = $request->validate([
            'category_id' => ['required', 'integer', 'exists:supply_categories,id'],
            'subcategory_id' => ['nullable', 'integer', 'exists:supply_subcategories,id'],
            'unit_measure' => ['required', 'string', 'max:20'],
            'current_stock' => ['nullable', 'numeric', 'min:0'],
            'minimum_stock' => ['nullable', 'numeric', 'min:0'],
            'description' => ['nullable', 'string', 'max:5000'],
            'thumbnail' => ['nullable', 'string', 'max:2000000'],
        ]);
        $supply = DB::transaction(function () use ($produto, $data) {
            $supply = Supply::query()->create([
                'category_id' => $data['category_id'], 'subcategory_id' => $data['subcategory_id'] ?? null,
                'name' => $produto->nome, 'description' => $data['description'] ?? $produto->descricao,
                'unit_measure' => $data['unit_measure'], 'current_stock' => $data['current_stock'] ?? $produto->estoque_informado ?? 0,
                'minimum_stock' => $data['minimum_stock'] ?? 0, 'status' => 'active',
            ]);
            $produto->update(['stock_type' => 'supply']);

            return $supply->load(['category', 'subcategory']);
        });

        LogHelper::log('update', null, "Moveu o produto {$produto->nome} para insumos.");

        return response()->json(['status' => 'success', 'message' => 'Produto convertido em insumo.', 'data' => $supply], 201);
    }

    public function sincronizar(ProdutosVhsysSyncService $syncService): JsonResponse
    {
        try {
            $resultado = $syncService->sincronizar();

            return response()->json([
                'status' => 'success',
                'message' => 'Produtos VHSYS sincronizados com sucesso.',
                'data' => $resultado,
            ]);
        } catch (\Throwable $exception) {
            report($exception);

            // Erro controlado para o front tratar sem expor detalhes sensiveis.
            return response()->json([
                'status' => 'error',
                'message' => 'Nao foi possivel sincronizar os produtos do VHSYS agora.',
            ], 502);
        }
    }

    public function sincronizarProduto(Request $request, ProdutoVhsys $produto, ProdutosVhsysSyncService $syncService): JsonResponse
    {
        try {
            return response()->json([
                'status' => 'success',
                'message' => 'Produto sincronizado com o VHSYS com sucesso.',
                'data' => $this->formatForUser($syncService->sincronizarProduto($produto), $request),
            ]);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json([
                'status' => 'error',
                'message' => 'Nao foi possivel sincronizar este produto com o VHSYS agora.',
            ], 502);
        }
    }

    public function update(Request $request, ProdutoVhsys $produto, ProdutosVhsysSyncService $syncService): JsonResponse
    {
        $validated = $request->validate([
            'desc_produto' => ['required', 'string', 'max:255'],
            'cod_produto' => ['nullable', 'string', 'max:100'],
            'id_categoria' => ['nullable', 'integer', 'min:1'],
            'marca_produto' => ['nullable', 'string', 'max:100'],
            'fornecedor_produto' => ['nullable', 'string', 'max:255'],
            'fornecedor_produto_id' => ['nullable', 'integer', 'min:1'],
            'minimo_produto' => ['nullable', 'numeric', 'min:0'],
            'maximo_produto' => ['nullable', 'numeric', 'min:0'],
            'estoque_produto' => ['nullable', 'numeric'],
            'unidade_produto' => ['nullable', 'string', 'max:20'],
            'valor_produto' => ['nullable', 'numeric', 'min:0'],
            'valor_custo_produto' => ['nullable', 'numeric', 'min:0'],
            'peso_produto' => ['nullable', 'numeric', 'min:0'],
            'peso_liq_produto' => ['nullable', 'numeric', 'min:0'],
            'icms_produto' => ['nullable', 'numeric', 'min:0'],
            'ipi_produto' => ['nullable', 'numeric', 'min:0'],
            'pis_produto' => ['nullable', 'numeric', 'min:0'],
            'cofins_produto' => ['nullable', 'numeric', 'min:0'],
            'unidade_tributavel' => ['nullable', 'string', 'max:20'],
            'beneficio_fiscal' => ['nullable', 'string', 'max:50'],
            'origem_produto' => ['nullable', 'integer', 'min:0', 'max:8'],
            'codigo_barra_produto' => ['nullable', 'string', 'max:50'],
            'ncm_produto' => ['nullable', 'string', 'max:20'],
            'cest_produto' => ['nullable', 'string', 'max:20'],
            'obs_produto' => ['nullable', 'string', 'max:5000'],
            'tipo_produto' => ['nullable', 'string', 'max:50'],
            'kit_produto' => ['nullable', 'in:Sim,Nao'],
            'status_produto' => ['required', 'in:Ativo,Inativo'],
        ]);
        $validated = $this->withoutWritablePrices($validated, $request);

        try {
            $updated = $syncService->atualizarProduto($produto, array_filter($validated, fn ($value) => $value !== null));
            LogHelper::log('update', null, "Editou o produto {$updated->nome}.");

            return response()->json(['status' => 'success', 'message' => 'Produto atualizado no VHSYS.', 'data' => $this->formatForUser($updated, $request)]);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json(['status' => 'error', 'message' => 'Nao foi possivel atualizar o produto no VHSYS. Nenhuma alteracao local foi confirmada.'], 502);
        }
    }

    public function destroy(Request $request, ProdutoVhsys $produto): JsonResponse
    {
        abort_if($produto->stock_type !== 'product', 422, 'Este registro não é mais um produto do estoque.');
        $name = $produto->nome;
        $produto->delete();
        LogHelper::log('cancel', null, "Moveu o produto {$name} para a lixeira.");

        return response()->json(['status' => 'success', 'message' => "Produto {$name} movido para a lixeira."]);
    }

    private function withoutWritablePrices(array $data, Request $request): array
    {
        if ($request->user()?->role !== 'admin') {
            unset($data['valor_produto'], $data['valor_custo_produto']);
        }

        return $data;
    }

    private function formatForUser(ProdutoVhsys $product, Request $request): ProdutoVhsys
    {
        if ($request->user()?->role !== 'admin') {
            $product->makeHidden(['preco_venda', 'preco_custo']);
            $product->setAttribute('dados_json', $this->withoutPriceFields($product->dados_json ?? []));
        }

        return $product;
    }
}
