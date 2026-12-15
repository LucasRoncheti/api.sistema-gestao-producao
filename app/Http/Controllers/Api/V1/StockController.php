<?php

namespace App\Http\Controllers\Api\V1;

use App\Helpers\LogHelper;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateStockAccessRequest;
use App\Models\ProdutoVhsys;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\StockSetting;
use App\Models\Supply;
use App\Models\SupplyCategory;
use App\Models\SupplySubcategory;
use App\Services\Stock\CatalogCloneService;
use App\Services\Stock\StockDashboardService;
use App\Services\Stock\StockManufacturingQuantityService;
use App\Services\Stock\SupplyManufacturingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StockController extends Controller
{
    private const SUPPLY_UNITS = [
        'UN', 'PC', 'PAR', 'CJ', 'CX', 'PCT', 'RL', 'M',
        'M2', 'M3', 'CM', 'MM', 'KG', 'G', 'L', 'ML',
    ];

    public function favorites(Request $request): JsonResponse
    {
        $rows = DB::table('stock_favorites')->where('user_id', $request->user()->id)->get(['item_type', 'item_id']);

        return response()->json(['status' => 'success', 'data' => ['product_ids' => $rows->where('item_type', 'product')->pluck('item_id')->values(), 'supply_ids' => $rows->where('item_type', 'supply')->pluck('item_id')->values()]]);
    }

    public function toggleFavorite(Request $request): JsonResponse
    {
        $data = $request->validate(['item_type' => ['required', Rule::in(['product', 'supply'])], 'item_id' => ['required', 'integer', 'min:1']]);
        $exists = $data['item_type'] === 'product' ? ProdutoVhsys::query()->whereKey($data['item_id'])->where('stock_type', 'product')->exists() : Supply::query()->whereKey($data['item_id'])->exists();
        abort_unless($exists, 404, 'Item não encontrado.');
        $query = DB::table('stock_favorites')->where(['user_id' => $request->user()->id, 'item_type' => $data['item_type'], 'item_id' => $data['item_id']]);
        $favorite = ! $query->exists();
        if ($favorite) {
            DB::table('stock_favorites')->insert([...$data, 'user_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
        } else {
            $query->delete();
        }

        return response()->json(['status' => 'success', 'data' => ['favorite' => $favorite]]);
    }

    public function dashboard(Request $request, StockDashboardService $dashboardService): JsonResponse
    {
        $data = $dashboardService->build();
        if ($request->user()?->role !== 'admin') {
            $data = $this->withoutFinancialStockData($data);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    private function withoutFinancialStockData(array $data): array
    {
        $financialKeys = [
            'product_inventory_cost_value',
            'product_inventory_sale_value',
            'products_without_cost',
            'cost_value',
            'cost_price',
            'sale_price',
        ];

        foreach ($data as $key => $value) {
            if (in_array((string) $key, $financialKeys, true)) {
                unset($data[$key]);
            } elseif (is_array($value)) {
                $data[$key] = $this->withoutFinancialStockData($value);
            }
        }

        return $data;
    }

    public function access(Request $request): JsonResponse
    {
        $setting = StockSetting::current()->load([
            'responsibleStage:id,stage_key,stage_name',
            'responsibleStages:id,stage_key,stage_name',
        ]);
        $stagePermissions = $setting->responsibleStages->map(fn ($stage) => [
            'id' => $stage->id,
            'stage_key' => $stage->stage_key,
            'stage_name' => $stage->stage_name,
            'permission' => $stage->pivot->permission,
            'permissions' => collect([
                StockSetting::PERMISSION_VIEW => (bool) $stage->pivot->can_view,
                StockSetting::PERMISSION_EDIT => (bool) $stage->pivot->can_edit,
                StockSetting::PERMISSION_STAGE_LIST => (bool) $stage->pivot->can_stage_list,
            ])->filter()->keys()->values()->all(),
        ])->values();
        $responsibleStages = $stagePermissions
            ->filter(fn ($stage) => in_array(StockSetting::PERMISSION_EDIT, $stage['permissions'], true))
            ->map(fn ($stage) => collect($stage)->except(['permission', 'permissions'])->all())
            ->values();

        if ($responsibleStages->isEmpty() && $setting->responsibleStage) {
            $responsibleStages = collect([$setting->responsibleStage]);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'can_manage' => $setting->userCanManage($request->user()),
                'can_view' => $setting->userCanView($request->user()),
                'can_adjust_stage_lists' => $setting->userCanAdjustStageLists($request->user()),
                'effective_permission' => $setting->userCanManage($request->user())
                    ? StockSetting::PERMISSION_EDIT
                    : ($setting->userCanAdjustStageLists($request->user())
                        ? StockSetting::PERMISSION_STAGE_LIST
                        : ($setting->userCanView($request->user()) ? StockSetting::PERMISSION_VIEW : null)),
                'effective_permissions' => collect([
                    StockSetting::PERMISSION_VIEW => $setting->userCanView($request->user()),
                    StockSetting::PERMISSION_EDIT => $setting->userCanManage($request->user()),
                    StockSetting::PERMISSION_STAGE_LIST => $setting->userCanAdjustStageLists($request->user()),
                ])->filter()->keys()->values(),
                'stage_permissions' => $stagePermissions,
                'responsible_stages' => $responsibleStages->values(),
                'responsible_stage' => $responsibleStages->first(),
            ],
        ]);
    }

    public function updateAccess(UpdateStockAccessRequest $request): JsonResponse
    {
        Gate::authorize('configureStock');
        $data = $request->validated();
        $stagePermissions = $data['stage_permissions'] ?? collect($data['responsible_stage_ids'])
            ->map(fn ($stageId) => ['stage_id' => $stageId, 'permissions' => [StockSetting::PERMISSION_EDIT]])
            ->all();

        $setting = StockSetting::current();
        DB::transaction(function () use ($setting, $stagePermissions) {
            $permissions = collect($stagePermissions)->map(function ($entry) {
                $capabilities = collect($entry['permissions'] ?? [$entry['permission'] ?? null])
                    ->filter()
                    ->unique()
                    ->values();

                return [...$entry, 'permissions' => $capabilities];
            })->filter(fn ($entry) => $entry['permissions']->isNotEmpty());

            $setting->responsibleStages()->sync($permissions->mapWithKeys(function ($entry) {
                $capabilities = $entry['permissions'];
                $legacyPermission = $capabilities->contains(StockSetting::PERMISSION_EDIT)
                    ? StockSetting::PERMISSION_EDIT
                    : ($capabilities->contains(StockSetting::PERMISSION_STAGE_LIST)
                        ? StockSetting::PERMISSION_STAGE_LIST
                        : StockSetting::PERMISSION_VIEW);

                return [(int) $entry['stage_id'] => [
                    'permission' => $legacyPermission,
                    'can_view' => $capabilities->contains(StockSetting::PERMISSION_VIEW),
                    'can_edit' => $capabilities->contains(StockSetting::PERMISSION_EDIT),
                    'can_stage_list' => $capabilities->contains(StockSetting::PERMISSION_STAGE_LIST),
                ]];
            })->all());
            $setting->update([
                'responsible_stage_id' => $permissions
                    ->first(fn ($entry) => $entry['permissions']->contains(StockSetting::PERMISSION_EDIT))['stage_id'] ?? null,
            ]);
        });
        LogHelper::log('update', null, 'Atualizou as permissões de estoque por etapa.');

        return $this->access($request);
    }

    public function categories(): JsonResponse
    {
        $categories = SupplyCategory::query()
            ->with(['subcategories' => fn ($query) => $query->orderBy('name')])
            ->orderBy('name')
            ->get();

        return response()->json(['status' => 'success', 'data' => $categories]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $this->authorizeManagement($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:supply_categories,name'],
            'description' => ['nullable', 'string'],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
        ]);

        $category = SupplyCategory::query()->create($data + ['status' => 'active']);

        return response()->json(['status' => 'success', 'data' => $category], 201);
    }

    public function updateCategory(Request $request, SupplyCategory $category): JsonResponse
    {
        $this->authorizeManagement($request);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('supply_categories', 'name')->ignore($category->id)],
            'description' => ['nullable', 'string'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
        ]);

        $category->update($data);

        return response()->json(['status' => 'success', 'data' => $category->fresh('subcategories')]);
    }

    public function subcategories(Request $request): JsonResponse
    {
        $subcategories = SupplySubcategory::query()
            ->with('category')
            ->when($request->query('category_id'), fn ($query, $categoryId) => $query->where('category_id', $categoryId))
            ->orderBy('name')
            ->get();

        return response()->json(['status' => 'success', 'data' => $subcategories]);
    }

    public function storeSubcategory(Request $request): JsonResponse
    {
        $this->authorizeManagement($request);
        $data = $request->validate([
            'category_id' => ['required', 'integer', 'exists:supply_categories,id'],
            'name' => ['required', 'string', 'max:255', Rule::unique('supply_subcategories', 'name')->where('category_id', $request->input('category_id'))],
            'description' => ['nullable', 'string'],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
        ]);

        $subcategory = SupplySubcategory::query()->create($data + ['status' => 'active']);

        return response()->json(['status' => 'success', 'data' => $subcategory->load('category')], 201);
    }

    public function updateSubcategory(Request $request, SupplySubcategory $subcategory): JsonResponse
    {
        $this->authorizeManagement($request);
        $categoryId = $request->input('category_id', $subcategory->category_id);
        $data = $request->validate([
            'category_id' => ['sometimes', 'required', 'integer', 'exists:supply_categories,id'],
            'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('supply_subcategories', 'name')->where('category_id', $categoryId)->ignore($subcategory->id)],
            'description' => ['nullable', 'string'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
        ]);

        $subcategory->update($data);

        return response()->json(['status' => 'success', 'data' => $subcategory->fresh('category')]);
    }

    public function supplies(Request $request, StockManufacturingQuantityService $manufacturingQuantityService): JsonResponse
    {
        $supplies = Supply::query()
            ->select('supplies.*')
            ->selectRaw('CASE WHEN stock_favorites.id IS NULL THEN 0 ELSE 1 END as is_favorite')
            ->leftJoin('stock_favorites', function ($join) use ($request) {
                $join->on('stock_favorites.item_id', '=', 'supplies.id')
                    ->where('stock_favorites.item_type', 'supply')
                    ->where('stock_favorites.user_id', $request->user()->id);
            })
            ->with(['category', 'subcategory', 'variations' => fn ($query) => $query->where('status', 'active')->withSum(['reservations as reserved_stock' => fn ($reservationQuery) => $reservationQuery->where('status', 'active')], 'quantity')->orderByDesc('is_default')->orderBy('name')])
            ->withSum(['reservations as reserved_stock' => fn ($query) => $query->where('status', 'active')], 'quantity')
            ->when($request->integer('supply_id') > 0, fn ($query) => $query->whereKey($request->integer('supply_id')))
            ->when(trim((string) $request->query('search')) !== '', fn ($query) => $query->where('name', 'like', '%'.trim((string) $request->query('search')).'%'))
            ->when($request->query('category_id'), fn ($query, $categoryId) => $query->where('category_id', $categoryId))
            ->when($request->query('subcategory_id'), fn ($query, $subcategoryId) => $query->where('subcategory_id', $subcategoryId))
            ->orderByDesc('is_favorite')
            ->orderBy('name')
            ->paginate(min(max((int) $request->query('per_page', 30), 1), 100));
        $manufacturingQuantities = $manufacturingQuantityService->supplyQuantities(
            $supplies->getCollection()->pluck('id')->all()
        );
        $variationManufacturingQuantities = $manufacturingQuantityService->supplyVariationQuantities(
            $supplies->getCollection()->flatMap(fn ($supply) => $supply->variations->pluck('id'))->all()
        );

        return response()->json([
            'status' => 'success',
            'data' => collect($supplies->items())->map(fn ($supply) => $this->formatSupply(
                $supply,
                $manufacturingQuantities[(int) $supply->id] ?? 0,
                $variationManufacturingQuantities
            )),
            'meta' => [
                'current_page' => $supplies->currentPage(),
                'last_page' => $supplies->lastPage(),
                'per_page' => $supplies->perPage(),
                'total' => $supplies->total(),
            ],
        ]);
    }

    public function storeSupply(Request $request): JsonResponse
    {
        $this->authorizeManagement($request);
        $data = $this->validateSupply($request);
        $data['thumbnail_path'] = $this->storeSupplyThumb($request);

        $supply = Supply::query()->create($data + ['status' => 'active']);
        LogHelper::log('create', null, "Criou o insumo {$supply->name}.");

        return response()->json(['status' => 'success', 'data' => $this->formatSupply($supply->load(['category', 'subcategory']))], 201);
    }

    public function updateSupply(Request $request, Supply $supply): JsonResponse
    {
        $this->authorizeManagement($request);
        $data = $this->validateSupply($request, true);

        if ($request->hasFile('thumbnail')) {
            $data['thumbnail_path'] = $this->storeSupplyThumb($request, $supply->thumbnail_path);
        }

        $supply->update($data);
        LogHelper::log('update', null, "Editou o insumo {$supply->name}.");

        return response()->json(['status' => 'success', 'data' => $this->formatSupply($supply->fresh(['category', 'subcategory']))]);
    }

    public function cloneSupply(Request $request, Supply $supply, CatalogCloneService $cloneService): JsonResponse
    {
        $this->authorizeManagement($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $name = trim($data['name']);

        if (Supply::withTrashed()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
            throw ValidationException::withMessages(['name' => 'Já existe um insumo com esse nome.']);
        }

        $clone = $cloneService->cloneSupply($supply, $name);
        LogHelper::log('create', null, "Copiou o insumo {$supply->name} como {$clone->name}, incluindo variações e composições.");

        return response()->json([
            'status' => 'success',
            'message' => 'Insumo copiado com variações e composições.',
            'data' => $this->formatSupply($clone),
        ], 201);
    }

    public function destroySupply(Request $request, Supply $supply): JsonResponse
    {
        $this->authorizeManagement($request);
        $name = $supply->name;
        $supply->delete();
        LogHelper::log('cancel', null, "Moveu o insumo {$name} para a lixeira.");

        return response()->json(['status' => 'success', 'message' => "Insumo {$name} movido para a lixeira."]);
    }

    public function trash(Request $request): JsonResponse
    {
        $this->authorizeManagement($request);
        $data = $request->validate([
            'type' => ['required', Rule::in(['product', 'supply'])],
            'search' => ['nullable', 'string', 'max:255'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $search = trim((string) ($data['search'] ?? ''));
        $perPage = (int) ($data['per_page'] ?? 30);

        if ($data['type'] === 'product') {
            abort_unless($request->user()?->role === 'admin', 403, 'Somente administradores podem acessar produtos arquivados.');
            $items = ProdutoVhsys::onlyTrashed()
                ->where('stock_type', 'product')
                ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner
                    ->where('nome', 'like', "%{$search}%")
                    ->orWhere('codigo', 'like', "%{$search}%")
                    ->when(is_numeric($search), fn ($numeric) => $numeric->orWhere('id_vhsys', (int) $search))))
                ->orderByDesc('deleted_at')
                ->paginate($perPage);
            $formatted = collect($items->items())->map(fn (ProdutoVhsys $product) => $this->formatProductForUser($product, $request));
        } else {
            $items = Supply::onlyTrashed()
                ->with(['category', 'subcategory'])
                ->when($search !== '', fn ($query) => $query->where('name', 'like', "%{$search}%"))
                ->orderByDesc('deleted_at')
                ->paginate($perPage);
            $formatted = collect($items->items())->map(fn ($supply) => $this->formatSupply($supply));
        }

        return response()->json([
            'status' => 'success',
            'data' => $formatted,
            'meta' => [
                'current_page' => $items->currentPage(),
                'last_page' => $items->lastPage(),
                'per_page' => $items->perPage(),
                'total' => $items->total(),
            ],
        ]);
    }

    public function restoreTrashItem(Request $request, string $type, int $id): JsonResponse
    {
        $this->authorizeManagement($request);
        abort_unless(in_array($type, ['product', 'supply'], true), 404);
        abort_if($type === 'product' && $request->user()?->role !== 'admin', 403, 'Somente administradores podem restaurar produtos.');

        $item = $type === 'product'
            ? ProdutoVhsys::onlyTrashed()->where('stock_type', 'product')->findOrFail($id)
            : Supply::onlyTrashed()->findOrFail($id);
        $item->restore();
        LogHelper::log('activate', null, "Restaurou um {$type} da lixeira.");

        return response()->json(['status' => 'success', 'message' => 'Item restaurado com sucesso.']);
    }

    public function movements(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'item_type' => ['nullable', Rule::in(['product', 'supply'])],
            'item_id' => ['nullable', 'integer', 'min:1'],
            'movement_type' => ['nullable', Rule::in([
                'entry',
                'exit',
                'adjustment',
                'correction',
                'production_consumption',
                'manufacturing_input',
                'manufacturing_output',
            ])],
            'search' => ['nullable', 'string', 'max:255'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $search = trim((string) ($filters['search'] ?? ''));

        $movements = $this->movementQuery()
            ->when($filters['item_type'] ?? null, fn ($query, $type) => $query->where('item_type', $type))
            ->when($filters['item_id'] ?? null, fn ($query, $id) => $query->where('item_id', $id))
            ->when($filters['movement_type'] ?? null, fn ($query, $type) => $query->where('movement_type', $type))
            ->when($filters['date_from'] ?? null, fn ($query, $date) => $query->whereDate('created_at', '>=', $date))
            ->when($filters['date_to'] ?? null, fn ($query, $date) => $query->whereDate('created_at', '<=', $date))
            ->when($search !== '', function ($query) use ($search) {
                $supplyIds = Supply::query()
                    ->where('name', 'like', "%{$search}%")
                    ->pluck('id');
                $productIds = ProdutoVhsys::query()
                    ->where(function ($productQuery) use ($search) {
                        $productQuery->where('nome', 'like', "%{$search}%")
                            ->orWhere('codigo', 'like', "%{$search}%");
                    })
                    ->pluck('id');

                $query->where(function ($movementQuery) use ($search, $supplyIds, $productIds) {
                    $movementQuery
                        ->where('note', 'like', "%{$search}%")
                        ->orWhereHas('entry', function ($entryQuery) use ($search) {
                            $entryQuery->where('supplier_name', 'like', "%{$search}%")
                                ->orWhere('supplier_document', 'like', "%{$search}%")
                                ->orWhere('invoice_number', 'like', "%{$search}%")
                                ->orWhere('purchase_order', 'like', "%{$search}%")
                                ->orWhere('batch_number', 'like', "%{$search}%");
                        })
                        ->orWhere(function ($itemQuery) use ($supplyIds) {
                            $itemQuery->where('item_type', 'supply')->whereIn('item_id', $supplyIds);
                        })
                        ->orWhere(function ($itemQuery) use ($productIds) {
                            $itemQuery->where('item_type', 'product')->whereIn('item_id', $productIds);
                        });
                });
            })
            ->paginate((int) ($filters['per_page'] ?? 20));

        return response()->json([
            'status' => 'success',
            'data' => collect($movements->items())->map(fn ($movement) => $this->formatMovement($movement, $request)),
            'meta' => [
                'current_page' => $movements->currentPage(),
                'last_page' => $movements->lastPage(),
                'per_page' => $movements->perPage(),
                'total' => $movements->total(),
            ],
        ]);
    }

    public function storeMovement(Request $request, SupplyManufacturingService $manufacturingService): JsonResponse
    {
        $this->authorizeManagement($request);
        $quantityRule = in_array($request->input('movement_type'), ['adjustment', 'correction'], true) ? 'min:0' : 'gt:0';
        $data = $request->validate([
            'item_type' => ['required', Rule::in(['product', 'supply'])],
            'item_id' => ['required', 'integer'],
            'variation_id' => ['nullable', 'integer'],
            'movement_type' => ['required', Rule::in(['entry', 'exit', 'adjustment', 'correction'])],
            'quantity' => ['required', 'numeric', $quantityRule],
            'input_quantity' => ['nullable', 'required_if:input_unit,linear_meter', 'numeric', $quantityRule],
            'input_unit' => ['nullable', 'required_with:input_quantity', Rule::in(['stock_unit', 'linear_meter'])],
            'unit_quantity' => ['nullable', 'numeric', $quantityRule],
            'note' => ['nullable', 'string'],
            'consume_components' => ['sometimes', 'boolean'],
        ]);

        $movement = DB::transaction(function () use ($data, $request, $manufacturingService) {
            $item = $this->findStockItem($data['item_type'], (int) $data['item_id'], true);
            $variationQuery = $data['item_type'] === 'supply' ? $item->variations() : $item->variations();
            $variation = isset($data['variation_id']) ? $variationQuery->lockForUpdate()->findOrFail($data['variation_id']) : null;
            if (! $variation) {
                abort_if($variationQuery->where('status', 'active')->count() > 1, 422, 'Selecione a variação movimentada.');
                $variation = $variationQuery->where('is_default', true)->lockForUpdate()->firstOrFail();
            }
            $previousStock = (float) $variation->current_stock;
            $quantity = (float) $data['quantity'];
            $inputQuantity = isset($data['input_quantity']) ? (float) $data['input_quantity'] : null;
            $inputUnit = $data['input_unit'] ?? null;

            if ($data['item_type'] === 'supply' && $item->unit_measure === 'M2' && $request->user()?->role === 'operator') {
                abort_unless($inputUnit === 'linear_meter' && $inputQuantity !== null, 422, 'Informe a quantidade deste insumo em metros lineares.');
            }

            if ($inputUnit === 'linear_meter') {
                abort_unless($inputQuantity !== null, 422, 'Informe a quantidade em metros lineares.');
                abort_unless($data['item_type'] === 'supply' && $item->unit_measure === 'M2', 422, 'Metro linear está disponível apenas para insumos controlados em M2.');
                abort_if(isset($data['unit_quantity']), 422, 'Escolha somente uma forma de informar a quantidade.');
                $squareMetersPerLinearMeter = (float) $item->sheet_height_cm / 100;
                abort_unless($squareMetersPerLinearMeter > 0, 422, 'Cadastre a altura do insumo para movimentar por metro linear.');
                $quantity = round($inputQuantity * $squareMetersPerLinearMeter, 4);
            }

            if ($data['item_type'] === 'supply' && isset($data['unit_quantity'])) {
                abort_if($item->unit_measure !== 'M2', 422, 'Movimentação por unidades está disponível apenas para insumos controlados em M2.');
                $height = (float) ($item->sheet_height_cm ?? 0);
                $width = (float) ($item->sheet_width_cm ?? 0);
                abort_if($height <= 0 || $width <= 0, 422, 'Cadastre altura e largura do insumo antes de movimentar por unidades.');
                $quantity = round((float) $data['unit_quantity'] * (($height * $width) / 10000), 4);
            }

            if ($data['item_type'] === 'supply' && $data['movement_type'] === 'entry' && ($data['consume_components'] ?? false)) {
                $result = $manufacturingService->manufacture(
                    $item,
                    $variation,
                    $quantity,
                    $data['note'] ?? null,
                    $request->user(),
                    'entry'
                );

                return $result['movement'];
            }

            $newStock = match ($data['movement_type']) {
                'entry' => $previousStock + $quantity,
                'exit' => $previousStock - $quantity,
                'adjustment', 'correction' => $quantity,
            };

            if ($newStock < 0) {
                abort(422, 'A movimentacao deixaria o estoque negativo.');
            }

            $variation->update(['current_stock' => $newStock]);
            $this->setItemStock($data['item_type'], $item, (float) $item->variations()->sum('current_stock'));

            return StockMovement::query()->create([
                'item_type' => $data['item_type'],
                'item_id' => (int) $data['item_id'],
                'supply_variation_id' => $data['item_type'] === 'supply' ? $variation->id : null,
                'product_variation_id' => $data['item_type'] === 'product' ? $variation->id : null,
                'movement_type' => $data['movement_type'],
                'quantity' => $quantity,
                'input_quantity' => $inputQuantity,
                'input_unit' => $inputUnit,
                'previous_stock' => $previousStock,
                'new_stock' => $newStock,
                'note' => $inputUnit === 'linear_meter'
                    ? trim(sprintf('%s%sMovimentação informada em %.4f m lineares (%.4f m²).', $data['note'] ?? '', empty($data['note']) ? '' : ' | ', $inputQuantity, $quantity))
                    : (isset($data['unit_quantity'])
                        ? trim(sprintf('%s%sMovimentação informada em %.4f unidade(s).', $data['note'] ?? '', empty($data['note']) ? '' : ' | ', (float) $data['unit_quantity']))
                        : ($data['note'] ?? null)),
                'user_id' => $request->user()?->id,
            ]);
        });

        return response()->json(['status' => 'success', 'data' => $this->formatMovement($movement->load('user'), $request)], 201);
    }

    public function items(Request $request): JsonResponse
    {
        $type = (string) $request->query('type', 'supply');
        $search = trim((string) $request->query('search', ''));

        if ($type === 'product') {
            $items = ProdutoVhsys::query()
                ->with(['variations' => fn ($query) => $query->where('status', 'active')->orderByDesc('is_default')->orderBy('name')])
                ->where('stock_type', 'product')
                ->when($search !== '', function ($query) use ($search) {
                    $query->where('nome', 'like', "%{$search}%")
                        ->orWhere('codigo', 'like', "%{$search}%")
                        ->orWhere('id_vhsys', is_numeric($search) ? (int) $search : -1);
                })
                ->orderBy('nome')
                ->limit(20)
                ->get()
                ->map(fn ($product) => [
                    'id' => $product->id,
                    'name' => $product->nome,
                    'code' => $request->user()?->role === 'admin' ? $product->codigo : null,
                    'stock' => $product->estoque_informado,
                    'unit' => $product->unidade,
                    'type' => 'product',
                    'variations' => $product->variations,
                ]);
        } else {
            $items = Supply::query()
                ->with(['variations' => fn ($query) => $query->where('status', 'active')
                    ->withSum(['reservations as reserved_stock' => fn ($reservationQuery) => $reservationQuery->where('status', 'active')], 'quantity')
                    ->orderByDesc('is_default')->orderBy('name')])
                ->when($search !== '', fn ($query) => $query->where('name', 'like', "%{$search}%"))
                ->orderBy('name')
                ->limit(20)
                ->get()
                ->map(fn ($supply) => [
                    'id' => $supply->id,
                    'name' => $supply->name,
                    'code' => null,
                    'stock' => $supply->current_stock,
                    'unit' => $supply->unit_measure,
                    'dimension_unit' => $supply->dimension_unit,
                    'type' => 'supply',
                    'physical_type' => $supply->physical_type,
                    'physical_type_label' => $supply->physical_type_label,
                    'stock_unit_quantity' => $supply->stock_unit_quantity,
                    'sheet_height_cm' => $supply->sheet_height_cm,
                    'sheet_width_cm' => $supply->sheet_width_cm,
                    'thumbnail_url' => $supply->thumbnail_path ? Storage::disk('public')->url($supply->thumbnail_path) : null,
                    'variations' => $supply->variations->map(function ($variation) {
                        $reserved = (float) ($variation->reserved_stock ?? 0);

                        return [
                            ...$variation->toArray(),
                            'reserved_stock' => $reserved,
                            'available_stock' => (float) $variation->current_stock - $reserved,
                        ];
                    }),
                ]);
        }

        return response()->json(['status' => 'success', 'data' => $items]);
    }

    private function validateSupply(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'category_id' => ['nullable', 'integer', 'exists:supply_categories,id'],
            'subcategory_id' => ['nullable', 'integer', 'exists:supply_subcategories,id'],
            'name' => [$required, 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'unit_measure' => [$required, 'string', Rule::in(self::SUPPLY_UNITS)],
            'dimension_unit' => ['nullable', Rule::in(['CM', 'M', 'MM'])],
            'stock_unit_quantity' => ['nullable', 'numeric', 'min:0'],
            'physical_type' => ['nullable', Rule::in(['sheet', 'roll', 'piece', 'package', 'other'])],
            'physical_type_label' => ['nullable', 'required_if:physical_type,other', 'string', 'max:80'],
            'sheet_height_cm' => ['nullable', 'numeric', 'gt:0'],
            'sheet_width_cm' => ['nullable', 'numeric', 'gt:0'],
            'current_stock' => ['nullable', 'numeric', 'min:0'],
            'minimum_stock' => ['nullable', 'numeric', 'min:0'],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
            'thumbnail' => ['nullable', 'image', 'max:4096'],
        ]);
    }

    private function authorizeManagement(Request $request): void
    {
        abort_unless(
            StockSetting::current()->userCanManage($request->user()),
            403,
            'Você pode consultar o estoque, mas não possui permissão para alterá-lo.'
        );
    }

    private function formatProductForUser(ProdutoVhsys $product, Request $request): ProdutoVhsys
    {
        if ($request->user()?->role === 'admin') {
            return $product;
        }

        $product->makeHidden(['preco_venda', 'preco_custo']);
        $product->setAttribute('dados_json', $this->withoutProductPriceFields($product->dados_json ?? []));

        return $product;
    }

    private function withoutProductPriceFields(array $data): array
    {
        $priceKeys = ['preco_produto', 'valor_produto', 'valor_custo_produto', 'preco_venda', 'preco_custo'];
        foreach ($data as $key => $value) {
            if (in_array(strtolower((string) $key), $priceKeys, true)) {
                unset($data[$key]);
            } elseif (is_array($value)) {
                $data[$key] = $this->withoutProductPriceFields($value);
            }
        }

        return $data;
    }

    private function storeSupplyThumb(Request $request, ?string $oldPath = null): ?string
    {
        if (! $request->hasFile('thumbnail')) {
            return null;
        }

        $newPath = $request->file('thumbnail')->store('supplies', 'public');

        if ($oldPath && $newPath) {
            Storage::disk('public')->delete($oldPath);
        }

        return $newPath;
    }

    private function formatSupply(Supply $supply, float $manufacturingQuantity = 0, array $variationManufacturingQuantities = []): array
    {
        $reservedStock = (float) ($supply->reserved_stock ?? StockReservation::query()
            ->where('supply_id', $supply->id)
            ->where('status', 'active')
            ->sum('quantity'));

        return [
            ...$supply->toArray(),
            'thumbnail_url' => $supply->thumbnail_path ? Storage::disk('public')->url($supply->thumbnail_path) : null,
            'reserved_stock' => $reservedStock,
            'available_stock' => (float) $supply->current_stock - $reservedStock,
            'manufacturing_quantity' => $manufacturingQuantity,
            'variations' => ($supply->relationLoaded('variations') ? $supply->variations : $supply->variations()->where('status', 'active')->orderByDesc('is_default')->orderBy('name')->get())->map(function ($variation) use ($variationManufacturingQuantities) {
                $reserved = (float) ($variation->reserved_stock ?? 0);

                return [...$variation->toArray(), 'reserved_stock' => $reserved, 'available_stock' => (float) $variation->current_stock - $reserved, 'manufacturing_quantity' => $variationManufacturingQuantities[$variation->id] ?? 0];
            }),
        ];
    }

    private function movementQuery()
    {
        return StockMovement::query()->with(['user', 'entry', 'supplyVariation', 'productVariation'])->latest();
    }

    private function formatMovement(StockMovement $movement, Request $request): array
    {
        $item = $this->findStockItem($movement->item_type, (int) $movement->item_id, false);

        return [
            ...$movement->toArray(),
            'item_name' => $movement->item_type === 'product' ? ($item?->nome ?? 'Produto removido') : ($item?->name ?? 'Insumo removido'),
            'variation_name' => $movement->supplyVariation?->name ?? $movement->productVariation?->name,
            'item_code' => $movement->item_type === 'product' && $request->user()?->role === 'admin' ? ($item?->codigo ?? null) : null,
            'user_name' => $movement->user?->name,
            'entry' => $movement->entry && $request->user()?->role !== 'admin'
                ? $movement->entry->makeHidden(['unit_cost', 'total_cost'])
                : $movement->entry,
        ];
    }

    private function findStockItem(string $type, int $id, bool $lock)
    {
        $query = $type === 'product'
            ? ($lock ? ProdutoVhsys::query() : ProdutoVhsys::withTrashed())
            : ($lock ? Supply::query() : Supply::withTrashed());
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->findOrFail($id);
    }

    private function getItemStock(string $type, $item): float
    {
        return (float) ($type === 'product' ? ($item->estoque_informado ?? 0) : ($item->current_stock ?? 0));
    }

    private function setItemStock(string $type, $item, float $stock): void
    {
        if ($type === 'product') {
            $item->update(['estoque_informado' => $stock]);

            return;
        }

        $item->update(['current_stock' => $stock]);
    }
}
