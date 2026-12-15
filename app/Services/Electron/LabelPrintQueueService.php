<?php

namespace App\Services\Electron;

use App\Models\LabelPrintEvent;
use App\Models\Orders;
use App\Models\Products;
use App\Models\Stage;
use App\Services\Orders\OrdersService;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LabelPrintQueueService
{
    private const DEFAULT_LOGO_PATH = '/logo/logo.png';

    private const CITY_COLUMNS = [
        'cidade',
        'endereco_cidade',
        'client_city',
        'city',
        'delivery_city',
        'shipping_city',
        'cliente_cidade',
        'cliente_endereco_cidade',
        'cliente_shipping_city',
    ];

    private const STATE_COLUMNS = [
        'uf',
        'state',
        'client_state',
        'delivery_state',
        'shipping_state',
        'cliente_uf',
        'cliente_state',
    ];

    private const OBSERVATION_COLUMNS = [
        'vhsys_order_notes',
    ];

    private const VHSYS_ORDER_NOTE_KEYS = [
        'obs_pedido',
        'observacao_pedido',
        'pedido_observacao',
        'observacao',
        'observacoes',
        'obs',
        'info_complementar',
        'dados_adicionais',
    ];

    private const CLIENT_TABLE_CANDIDATES = ['clients', 'clientes', 'customers'];

    private const CLIENT_ID_COLUMNS = ['id', 'client_id', 'cliente_id'];

    private const CLIENT_CITY_COLUMNS = ['cidade', 'endereco_cidade', 'shipping_city', 'client_city', 'city'];

    private const CLIENT_STATE_COLUMNS = ['uf', 'state', 'shipping_state', 'client_state'];

    private array $externalClientCache = [];

    private array $externalOrderCache = [];

    public function __construct(private readonly OrdersService $ordersService) {}

    public function findPackagingStage(): ?Stage
    {
        return Stage::query()
            ->whereRaw('LOWER(stage_name) = ?', ['embalagem'])
            ->where('active', true)
            ->first();
    }

    public function listItemsForStage(Stage $stage): Collection
    {
        if (Schema::hasTable('production_item_queues')) {
            return $this->listFromProductionItemQueues($stage);
        }

        return $this->listFromProducts($stage);
    }

    private function listFromProductionItemQueues(Stage $stage): Collection
    {
        $ordersWithPackagingItems = Products::query()
            ->join('orders', 'orders.order_id', '=', 'products.order_id')
            ->join('production_item_queues', 'production_item_queues.product_id', '=', 'products.id')
            ->where('production_item_queues.current_stage_id', $stage->id)
            ->whereNotIn('production_item_queues.status', ['done', 'skipped'])
            ->groupBy('orders.order_id')
            ->select([
                'orders.order_id',
                DB::raw('MAX(production_item_queues.updated_at) as queue_updated_at'),
            ])
            ->pluck('queue_updated_at', 'orders.order_id');

        if ($ordersWithPackagingItems->isEmpty()) {
            return collect();
        }

        return $this->listOrdersForLabels($stage, $ordersWithPackagingItems);
    }

    private function listFromProducts(Stage $stage): Collection
    {
        $ordersWithPackagingItems = Products::query()
            ->join('orders', 'orders.order_id', '=', 'products.order_id')
            ->where('products.current_stage_id', $stage->id)
            ->where('products.product_status', '!=', 'done')
            ->groupBy('orders.order_id')
            ->select([
                'orders.order_id',
                DB::raw('MAX(products.updated_at) as queue_updated_at'),
            ])
            ->pluck('queue_updated_at', 'orders.order_id');

        if ($ordersWithPackagingItems->isEmpty()) {
            return collect();
        }

        return $this->listOrdersForLabels($stage, $ordersWithPackagingItems);
    }

    public function listHistory(array $filters): LengthAwarePaginator
    {
        $orders = Orders::query()->whereHas('products');

        if ($client = trim((string) ($filters['client'] ?? ''))) {
            $orders->where('client_name', 'like', '%'.$client.'%');
        }
        if ($number = ltrim(trim((string) ($filters['order'] ?? '')), '#')) {
            $orders->where(fn ($query) => $query
                ->where('order_sequence', 'like', '%'.$number.'%')
                ->orWhere('order_id', 'like', '%'.$number.'%'));
        }
        if ($product = trim((string) ($filters['product'] ?? ''))) {
            $orders->whereHas('products', fn ($query) => $query
                ->where('product_description', 'like', '%'.$product.'%'));
        }

        $page = $orders->orderByDesc('order_date')->orderByDesc('id')->paginate(20);
        $orderIds = $page->getCollection()->mapWithKeys(fn (Orders $order) => [$order->order_id => null]);
        $positions = $page->getCollection()->pluck('id')->flip();
        $labels = $orderIds->isEmpty() ? collect() : $this->listOrdersForLabels(null, $orderIds, false);

        return $page->setCollection($labels->sortBy(fn ($item) => $positions[$item['pedido_id']])->values());
    }

    private function listOrdersForLabels(?Stage $stage, Collection $ordersWithPackagingItems, bool $fetchExternal = true): Collection
    {
        $eventsAggregate = $this->labelEventsAggregate();

        return Products::query()
            ->join('orders', 'orders.order_id', '=', 'products.order_id')
            ->when($this->clientJoinConfig(), fn ($query, $config) => $query->leftJoin(
                $config['table'].' as label_clients',
                'label_clients.'.$config['id_column'],
                '=',
                'orders.client_id'
            ))
            ->leftJoinSub($eventsAggregate, 'label_events', function ($join) {
                $join->on('label_events.product_id', '=', 'products.id');
            })
            ->whereIn('orders.order_id', $ordersWithPackagingItems->keys()->all())
            ->select([
                'products.id as item_id',
                'orders.id as pedido_id',
                'orders.order_id',
                'orders.order_sequence',
                'orders.client_id',
                'orders.order_status',
                'orders.client_name as cliente',
                $this->optionalOrderColumnSelect(['client_address', 'endereco', 'address', 'delivery_address', 'shipping_address'], 'endereco_raw'),
                ...$this->optionalOrderColumnsSelect(self::CITY_COLUMNS, 'cidade_raw'),
                ...$this->optionalOrderColumnsSelect(self::STATE_COLUMNS, 'uf_raw'),
                ...$this->optionalOrderColumnsSelect(self::OBSERVATION_COLUMNS, 'observacao_raw'),
                ...$this->optionalClientColumnsSelect(self::CLIENT_CITY_COLUMNS, 'cidade_cliente_raw'),
                ...$this->optionalClientColumnsSelect(self::CLIENT_STATE_COLUMNS, 'uf_cliente_raw'),
                'products.product_description as produto',
                'products.product_quantity as quantidade',
                'products.product_barcode',
                'products.product_notes as observacoes_produto',
                'products.created_at',
                'products.updated_at',
                DB::raw('COALESCE(label_events.print_count, 0) as print_count'),
                DB::raw('COALESCE(label_events.reprint_count, 0) as reprint_count'),
                'label_events.first_printed_at',
                'label_events.last_printed_at',
                'label_events.last_reprinted_at',
            ])
            ->orderByDesc('products.updated_at')
            ->orderBy('products.id')
            ->get()
            ->groupBy('order_id')
            ->map(fn (Collection $items) => $this->formatOrderQueueItem(
                $items,
                $stage,
                $ordersWithPackagingItems[(string) $items->first()->order_id] ?? null,
                $fetchExternal
            ))
            ->sortByDesc(fn (array $item) => (string) ($item['updated_at'] ?? ''))
            ->values();
    }

    public function markPrinted(int $orderLabelId, ?string $printerName = null, bool $fromHistory = false): ?array
    {
        $products = $fromHistory ? $this->findOrderProducts($orderLabelId) : $this->findOrderProductsForPackagingLabel($orderLabelId);

        if ($products->isEmpty()) {
            return null;
        }

        $events = $this->createPrintEvents($products, 'impressao', $printerName);

        return [
            'item_id' => (int) $products->first()->order_internal_id,
            'pedido_id' => (int) $products->first()->order_internal_id,
            'impresso' => true,
            'impresso_em' => $events->last()?->printed_at,
        ];
    }

    public function registerReprint(int $orderLabelId, ?string $printerName = null, bool $fromHistory = false): ?array
    {
        $products = $fromHistory ? $this->findOrderProducts($orderLabelId) : $this->findOrderProductsForPackagingLabel($orderLabelId);

        if ($products->isEmpty()) {
            return null;
        }

        $events = $this->createPrintEvents($products, 'reimpressao', $printerName);
        $stats = $this->printStatsForOrderProducts($products->pluck('id')->all());

        return [
            'item_id' => (int) $products->first()->order_internal_id,
            'pedido_id' => (int) $products->first()->order_internal_id,
            'impresso' => true,
            'impresso_em' => $stats['first_printed_at'] ?? $events->last()?->printed_at,
            'ultima_reimpressao_em' => $events->last()?->printed_at,
            'reimpressoes' => (int) ($stats['reprint_count'] ?? 0),
        ];
    }

    private function labelEventsAggregate()
    {
        $hasEventType = Schema::hasColumn('label_print_events', 'event_type');
        $reprintCountSql = $hasEventType
            ? "SUM(CASE WHEN event_type = 'reimpressao' THEN 1 ELSE 0 END)"
            : '0';
        $lastReprintedSql = $hasEventType
            ? "MAX(CASE WHEN event_type = 'reimpressao' THEN printed_at ELSE NULL END)"
            : 'NULL';

        return LabelPrintEvent::query()
            ->selectRaw("
                product_id,
                COUNT(*) as print_count,
                {$reprintCountSql} as reprint_count,
                MIN(printed_at) as first_printed_at,
                MAX(printed_at) as last_printed_at,
                {$lastReprintedSql} as last_reprinted_at
            ")
            ->groupBy('product_id');
    }

    private function findOrderProductsForPackagingLabel(int $orderLabelId): Collection
    {
        $stage = $this->findPackagingStage();

        if (! $stage) {
            return collect();
        }

        $order = Orders::query()
            ->where('id', $orderLabelId)
            ->first(['id', 'order_id']);

        if (! $order) {
            $product = Products::query()
                ->join('orders', 'orders.order_id', '=', 'products.order_id')
                ->where('products.id', $orderLabelId)
                ->first(['orders.id as order_internal_id', 'orders.order_id']);

            if (! $product) {
                return collect();
            }

            $order = (object) [
                'id' => (int) $product->order_internal_id,
                'order_id' => (string) $product->order_id,
            ];
        }

        if (Schema::hasTable('production_item_queues')) {
            $isInPackaging = DB::table('production_item_queues')
                ->join('products', 'products.id', '=', 'production_item_queues.product_id')
                ->where('products.order_id', $order->order_id)
                ->where('production_item_queues.current_stage_id', $stage->id)
                ->whereNotIn('production_item_queues.status', ['done', 'skipped'])
                ->exists();

            if (! $isInPackaging) {
                return collect();
            }
        }

        return Products::query()
            ->where('order_id', $order->order_id)
            ->when(! Schema::hasTable('production_item_queues'), function ($query) use ($stage) {
                $query->whereExists(function ($subquery) use ($stage) {
                    $subquery
                        ->selectRaw('1')
                        ->from('products as packaging_products')
                        ->whereColumn('packaging_products.order_id', 'products.order_id')
                        ->where('packaging_products.current_stage_id', $stage->id)
                        ->where('packaging_products.product_status', '!=', 'done');
                });
            })
            ->select('products.*')
            ->selectRaw('? as order_internal_id', [(int) $order->id])
            ->orderBy('products.id')
            ->get();
    }

    private function findOrderProducts(int $orderId): Collection
    {
        return Products::query()
            ->join('orders', 'orders.order_id', '=', 'products.order_id')
            ->where('orders.id', $orderId)
            ->select('products.*', 'orders.id as order_internal_id')
            ->orderBy('products.id')
            ->get();
    }

    private function createPrintEvents(Collection $products, string $eventType, ?string $printerName = null): Collection
    {
        return DB::transaction(fn () => $products
            ->map(fn (Products $product) => $this->createPrintEvent($product, $eventType, $printerName))
            ->values());
    }

    private function createPrintEvent(Products $product, string $eventType, ?string $printerName = null): LabelPrintEvent
    {
        $payload = [
            'product_id' => (int) $product->id,
            'product_barcode' => (string) $product->product_barcode,
            'printed_by_user_id' => null,
            'printed_at' => now(),
        ];

        if (Schema::hasColumn('label_print_events', 'event_type')) {
            $payload['event_type'] = $eventType;
        }

        if (Schema::hasColumn('label_print_events', 'origin')) {
            $payload['origin'] = 'electron';
        }

        if (Schema::hasColumn('label_print_events', 'printer_name')) {
            $payload['printer_name'] = $printerName;
        }

        return LabelPrintEvent::query()->create($payload);
    }

    private function printStatsForOrderProducts(array $productIds): array
    {
        $stats = $this->labelEventsAggregate()
            ->whereIn('product_id', $productIds)
            ->get()
            ->keyBy('product_id');

        if (empty($productIds) || $stats->isEmpty()) {
            return [
                'print_count' => 0,
                'reprint_count' => 0,
                'first_printed_at' => null,
                'last_printed_at' => null,
                'last_reprinted_at' => null,
            ];
        }

        $productStats = collect($productIds)->map(fn ($productId) => $stats->get($productId));

        return $this->summarizePrintStats($productStats);
    }

    private function summarizePrintStats(Collection $productStats): array
    {
        return [
            'print_count' => $productStats->every(fn ($item) => ((int) ($item->print_count ?? 0)) > 0) ? 1 : 0,
            'reprint_count' => (int) $productStats
                ->map(fn ($item) => (int) ($item->reprint_count ?? 0))
                ->min(),
            'first_printed_at' => $productStats
                ->pluck('first_printed_at')
                ->filter()
                ->max(),
            'last_printed_at' => $productStats
                ->pluck('last_printed_at')
                ->filter()
                ->max(),
            'last_reprinted_at' => $productStats
                ->pluck('last_reprinted_at')
                ->filter()
                ->max(),
        ];
    }

    private function formatOrderQueueItem(Collection $items, ?Stage $stage, mixed $queueUpdatedAt, bool $fetchExternal = true): array
    {
        $item = $items->first();
        $printStats = $this->summarizePrintStats($items);
        $externalClient = $fetchExternal ? $this->externalClientData($item->client_id ?? null) : [];
        $cidade = $this->formatCity(
            $this->firstNonEmpty([
                $this->firstExternalValue($externalClient, ['cidade_cliente', 'endereco_cidade', 'shipping_city', 'cidade', 'city']),
                $this->firstFilledAliasValue($item, 'cidade_cliente_raw', self::CLIENT_CITY_COLUMNS),
                $this->firstFilledAliasValue($item, 'cidade_raw', self::CITY_COLUMNS),
            ]),
            $this->firstNonEmpty([
                $this->firstExternalValue($externalClient, ['uf_cliente', 'uf', 'state', 'shipping_state']),
                $this->firstFilledAliasValue($item, 'uf_cliente_raw', self::CLIENT_STATE_COLUMNS),
                $this->firstFilledAliasValue($item, 'uf_raw', self::STATE_COLUMNS),
            ])
        );
        $observacao = $this->normalizeLabelObservation(
            $this->firstNonEmpty([
                $this->firstFilledAliasValue($item, 'observacao_raw', self::OBSERVATION_COLUMNS),
                $fetchExternal ? $this->externalOrderObservation($item->order_id ?? null) : '',
            ])
        );
        $logoUrl = $this->logoUrl();
        $products = $items
            ->sortBy('item_id')
            ->map(function ($product) {
                return [
                    'id' => (int) $product->item_id,
                    'produto' => (string) $product->produto,
                    'descricao' => (string) $product->produto,
                    'quantidade' => is_numeric($product->quantidade) ? (float) $product->quantidade : null,
                    'observacoes' => (string) ($product->observacoes_produto ?? ''),
                    'barcode' => (string) ($product->product_barcode ?? ''),
                ];
            })
            ->values()
            ->all();
        $productSummary = collect($products)
            ->map(function (array $product) {
                $quantity = is_numeric($product['quantidade'] ?? null)
                    ? rtrim(rtrim(number_format((float) $product['quantidade'], 2, ',', ''), '0'), ',')
                    : null;

                return $quantity
                    ? "{$product['produto']} ({$quantity}x)"
                    : $product['produto'];
            })
            ->implode(' | ');
        $quantityTotal = collect($products)
            ->pluck('quantidade')
            ->filter(fn ($quantity) => is_numeric($quantity))
            ->sum();

        return [
            'item_id' => (int) $item->pedido_id,
            'pedido_id' => (int) $item->pedido_id,
            'logo_url' => $logoUrl,
            'logoUrl' => $logoUrl,
            'numero_pedido' => $this->formatOrderNumber($item),
            'pedido' => $this->formatOrderNumber($item),
            'nota_fiscal' => '',
            'notaFiscal' => '',
            'transportadora' => '',
            'cliente' => (string) $item->cliente,
            'endereco' => (string) ($item->endereco_raw ?? ''),
            'cidade' => $cidade,
            'city' => $cidade,
            'produto' => $productSummary,
            'produtos' => $products,
            'itens' => $products,
            'quantidade' => $quantityTotal > 0 ? (float) $quantityTotal : null,
            'quantidade_itens' => count($products),
            'etapa_atual' => $stage?->stage_name ?? 'Histórico',
            'status_pedido' => (string) $item->order_status,
            'impresso' => (int) ($printStats['print_count'] ?? 0) > 0,
            'impresso_em' => $printStats['first_printed_at'] ?? null,
            'ultima_reimpressao_em' => $printStats['last_reprinted_at'] ?? null,
            'reimpressoes' => (int) ($printStats['reprint_count'] ?? 0),
            'observacoes' => $observacao,
            'observacao' => $observacao,
            'observation' => $observacao,
            'created_at' => $items->pluck('created_at')->filter()->min(),
            'updated_at' => $queueUpdatedAt ?? $items->pluck('updated_at')->filter()->max(),
        ];
    }

    private function formatOrderNumber(object $item): string
    {
        if (str_starts_with((string) ($item->order_id ?? ''), 'PROD-')) {
            return (string) $item->order_id;
        }
        $sequence = trim((string) ($item->order_sequence ?? ''));

        if ($sequence !== '') {
            return str_starts_with($sequence, '#') ? $sequence : '#'.$sequence;
        }

        return (string) ($item->order_id ?? '');
    }

    private function optionalOrderColumnSelect(array $candidates, string $alias)
    {
        $column = $this->firstExistingOrderColumn($candidates);

        if (! $column) {
            return DB::raw("'' as {$alias}");
        }

        return "orders.{$column} as {$alias}";
    }

    private function optionalOrderColumnsSelect(array $candidates, string $aliasPrefix): array
    {
        $selects = [];

        foreach ($candidates as $candidate) {
            if (Schema::hasColumn('orders', $candidate)) {
                $selects[] = "orders.{$candidate} as {$aliasPrefix}_{$candidate}";
            }
        }

        if (empty($selects)) {
            return [DB::raw("'' as {$aliasPrefix}")];
        }

        return $selects;
    }

    private function optionalClientColumnsSelect(array $candidates, string $aliasPrefix): array
    {
        $config = $this->clientJoinConfig();

        if (! $config) {
            return [DB::raw("'' as {$aliasPrefix}")];
        }

        $selects = [];

        foreach ($candidates as $candidate) {
            if (Schema::hasColumn($config['table'], $candidate)) {
                $selects[] = "label_clients.{$candidate} as {$aliasPrefix}_{$candidate}";
            }
        }

        if (empty($selects)) {
            return [DB::raw("'' as {$aliasPrefix}")];
        }

        return $selects;
    }

    private function optionalOrderColumnGroupBy(array $candidates): array
    {
        $column = $this->firstExistingOrderColumn($candidates);

        return $column ? ["orders.{$column}"] : [];
    }

    private function optionalOrderColumnsGroupBy(array $candidates): array
    {
        return collect($candidates)
            ->filter(fn ($column) => Schema::hasColumn('orders', $column))
            ->map(fn ($column) => "orders.{$column}")
            ->values()
            ->all();
    }

    private function optionalClientColumnsGroupBy(array $candidates): array
    {
        $config = $this->clientJoinConfig();

        if (! $config) {
            return [];
        }

        return collect($candidates)
            ->filter(fn ($column) => Schema::hasColumn($config['table'], $column))
            ->map(fn ($column) => "label_clients.{$column}")
            ->values()
            ->all();
    }

    private function firstExistingOrderColumn(array $candidates): ?string
    {
        foreach ($candidates as $column) {
            if (Schema::hasColumn('orders', $column)) {
                return $column;
            }
        }

        return null;
    }

    private function formatCity(mixed $city, mixed $state): string
    {
        $city = trim((string) $city);
        $state = trim((string) $state);

        if ($city === '') {
            return '';
        }

        return $state !== '' ? "{$city} - {$state}" : $city;
    }

    private function firstFilledAliasValue(object $item, string $aliasPrefix, array $columns): string
    {
        foreach ($columns as $column) {
            $property = "{$aliasPrefix}_{$column}";
            $value = trim((string) ($item->{$property} ?? ''));

            if ($value !== '') {
                return $value;
            }
        }

        return trim((string) ($item->{$aliasPrefix} ?? ''));
    }

    private function normalizeLabelObservation(mixed $value): string
    {
        return trim(preg_replace('/\s+/', ' ', (string) $value) ?? '');
    }

    private function firstNonEmpty(array $values): string
    {
        foreach ($values as $value) {
            $normalized = trim((string) $value);

            if ($normalized !== '') {
                return $normalized;
            }
        }

        return '';
    }

    private function externalClientData(mixed $clientId): array
    {
        if (app()->runningUnitTests()) {
            return [];
        }

        $clientId = trim((string) $clientId);

        if ($clientId === '') {
            return [];
        }

        if (array_key_exists($clientId, $this->externalClientCache)) {
            return $this->externalClientCache[$clientId];
        }

        $response = $this->ordersService->fetchExternalClient($clientId);
        $data = is_array($response['data'] ?? null) ? $response['data'] : [];

        if (array_is_list($data)) {
            $data = is_array($data[0] ?? null) ? $data[0] : [];
        }

        $this->externalClientCache[$clientId] = $data;

        return $data;
    }

    private function externalOrderObservation(mixed $orderId): string
    {
        if (app()->runningUnitTests()) {
            return '';
        }

        $orderId = trim((string) $orderId);

        if ($orderId === '') {
            return '';
        }

        if (! array_key_exists($orderId, $this->externalOrderCache)) {
            $response = $this->ordersService->fetchExternalOrder($orderId);
            $data = is_array($response['data'] ?? null) ? $response['data'] : [];
            if (array_is_list($data)) {
                $data = is_array($data[0] ?? null) ? $data[0] : [];
            }
            $this->externalOrderCache[$orderId] = $data;
        }

        return $this->firstExternalValue($this->externalOrderCache[$orderId], self::VHSYS_ORDER_NOTE_KEYS);
    }

    private function firstExternalValue(array $payload, array $keys): string
    {
        foreach ($keys as $key) {
            $value = trim((string) ($payload[$key] ?? ''));

            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function clientJoinConfig(): ?array
    {
        foreach (self::CLIENT_TABLE_CANDIDATES as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach (self::CLIENT_ID_COLUMNS as $idColumn) {
                if (Schema::hasColumn($table, $idColumn)) {
                    return [
                        'table' => $table,
                        'id_column' => $idColumn,
                    ];
                }
            }
        }

        return null;
    }

    private function logoUrl(): string
    {
        return rtrim((string) config('app.url'), '/').self::DEFAULT_LOGO_PATH;
    }
}
