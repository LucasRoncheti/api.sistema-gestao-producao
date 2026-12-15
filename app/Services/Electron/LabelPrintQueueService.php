<?php

namespace App\Services\Electron;

use App\Models\LabelPrintEvent;
use App\Models\Products;
use App\Models\Stage;
use App\Services\Orders\OrdersService;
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

    public function __construct(private readonly OrdersService $ordersService)
    {
    }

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
        $eventsAggregate = $this->labelEventsAggregate();

        return Products::query()
            ->join('orders', 'orders.order_id', '=', 'products.order_id')
            ->join('production_item_queues', 'production_item_queues.product_id', '=', 'products.id')
            ->when($this->clientJoinConfig(), fn ($query, $config) => $query->leftJoin(
                $config['table'].' as label_clients',
                'label_clients.'.$config['id_column'],
                '=',
                'orders.client_id'
            ))
            ->leftJoinSub($eventsAggregate, 'label_events', function ($join) {
                $join->on('label_events.product_id', '=', 'products.id');
            })
            ->where('production_item_queues.current_stage_id', $stage->id)
            ->whereNotIn('production_item_queues.status', ['done', 'skipped'])
            ->select([
                'products.id as item_id',
                'orders.id as pedido_id',
                'orders.order_id',
                'orders.order_sequence',
                'orders.client_id',
                'orders.client_name as cliente',
                $this->optionalOrderColumnSelect(['client_address', 'endereco', 'address', 'delivery_address', 'shipping_address'], 'endereco_raw'),
                ...$this->optionalOrderColumnsSelect(self::CITY_COLUMNS, 'cidade_raw'),
                ...$this->optionalOrderColumnsSelect(self::STATE_COLUMNS, 'uf_raw'),
                ...$this->optionalOrderColumnsSelect(self::OBSERVATION_COLUMNS, 'observacao_raw'),
                ...$this->optionalClientColumnsSelect(self::CLIENT_CITY_COLUMNS, 'cidade_cliente_raw'),
                ...$this->optionalClientColumnsSelect(self::CLIENT_STATE_COLUMNS, 'uf_cliente_raw'),
                'products.product_description as produto',
                'products.product_quantity as quantidade',
                'products.product_notes as observacoes_produto',
                'products.created_at',
                'products.updated_at',
                DB::raw('COALESCE(label_events.print_count, 0) as print_count'),
                DB::raw('COALESCE(label_events.reprint_count, 0) as reprint_count'),
                'label_events.first_printed_at',
                'label_events.last_printed_at',
                'label_events.last_reprinted_at',
                DB::raw('MAX(production_item_queues.updated_at) as queue_updated_at'),
            ])
            ->groupBy([
                'products.id',
                'orders.id',
                'orders.order_id',
                'orders.order_sequence',
                'orders.client_id',
                'orders.client_name',
                ...$this->optionalOrderColumnGroupBy(['client_address', 'endereco', 'address', 'delivery_address', 'shipping_address']),
                ...$this->optionalOrderColumnsGroupBy(self::CITY_COLUMNS),
                ...$this->optionalOrderColumnsGroupBy(self::STATE_COLUMNS),
                ...$this->optionalOrderColumnsGroupBy(self::OBSERVATION_COLUMNS),
                ...$this->optionalClientColumnsGroupBy(self::CLIENT_CITY_COLUMNS),
                ...$this->optionalClientColumnsGroupBy(self::CLIENT_STATE_COLUMNS),
                'products.product_description',
                'products.product_quantity',
                'products.product_notes',
                'products.created_at',
                'products.updated_at',
                'label_events.print_count',
                'label_events.reprint_count',
                'label_events.first_printed_at',
                'label_events.last_printed_at',
                'label_events.last_reprinted_at',
            ])
            ->orderByDesc(DB::raw('MAX(production_item_queues.updated_at)'))
            ->orderByDesc('products.updated_at')
            ->get()
            ->map(fn ($item) => $this->formatQueueItem($item, $stage));
    }

    private function listFromProducts(Stage $stage): Collection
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
            ->where('products.current_stage_id', $stage->id)
            ->where('products.product_status', '!=', 'done')
            ->orderByDesc('products.updated_at')
            ->orderBy('products.id')
            ->get([
                'products.id as item_id',
                'orders.id as pedido_id',
                'orders.order_id',
                'orders.order_sequence',
                'orders.client_id',
                'orders.client_name as cliente',
                $this->optionalOrderColumnSelect(['client_address', 'endereco', 'address', 'delivery_address', 'shipping_address'], 'endereco_raw'),
                ...$this->optionalOrderColumnsSelect(self::CITY_COLUMNS, 'cidade_raw'),
                ...$this->optionalOrderColumnsSelect(self::STATE_COLUMNS, 'uf_raw'),
                ...$this->optionalOrderColumnsSelect(self::OBSERVATION_COLUMNS, 'observacao_raw'),
                ...$this->optionalClientColumnsSelect(self::CLIENT_CITY_COLUMNS, 'cidade_cliente_raw'),
                ...$this->optionalClientColumnsSelect(self::CLIENT_STATE_COLUMNS, 'uf_cliente_raw'),
                'products.product_description as produto',
                'products.product_quantity as quantidade',
                'products.product_notes as observacoes_produto',
                'products.created_at',
                'products.updated_at',
                DB::raw('COALESCE(label_events.print_count, 0) as print_count'),
                DB::raw('COALESCE(label_events.reprint_count, 0) as reprint_count'),
                'label_events.first_printed_at',
                'label_events.last_printed_at',
                'label_events.last_reprinted_at',
            ])
            ->map(fn ($item) => $this->formatQueueItem($item, $stage));
    }

    public function markPrinted(int $productId, ?string $printerName = null): ?array
    {
        $product = $this->findProductInPackaging($productId);

        if (! $product) {
            return null;
        }

        $event = $this->createPrintEvent($product, 'impressao', $printerName);

        return [
            'item_id' => (int) $product->id,
            'impresso' => true,
            'impresso_em' => $event->printed_at,
        ];
    }

    public function registerReprint(int $productId, ?string $printerName = null): ?array
    {
        $product = $this->findProductInPackaging($productId);

        if (! $product) {
            return null;
        }

        $event = $this->createPrintEvent($product, 'reimpressao', $printerName);
        $stats = $this->printStatsForProduct($productId);

        return [
            'item_id' => (int) $product->id,
            'impresso' => true,
            'impresso_em' => $stats->first_printed_at ?? $event->printed_at,
            'ultima_reimpressao_em' => $event->printed_at,
            'reimpressoes' => (int) ($stats->reprint_count ?? 0),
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

    private function findProductInPackaging(int $productId): ?Products
    {
        $stage = $this->findPackagingStage();

        if (! $stage) {
            return null;
        }

        if (Schema::hasTable('production_item_queues')) {
            $isInPackaging = DB::table('production_item_queues')
                ->where('product_id', $productId)
                ->where('current_stage_id', $stage->id)
                ->whereNotIn('status', ['done', 'skipped'])
                ->exists();

            if (! $isInPackaging) {
                return null;
            }
        }

        return Products::query()
            ->where('id', $productId)
            ->when(! Schema::hasTable('production_item_queues'), fn ($query) => $query->where('current_stage_id', $stage->id))
            ->first();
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

    private function printStatsForProduct(int $productId): object
    {
        return $this->labelEventsAggregate()
            ->where('product_id', $productId)
            ->first() ?? (object) [
                'print_count' => 0,
                'reprint_count' => 0,
                'first_printed_at' => null,
                'last_printed_at' => null,
                'last_reprinted_at' => null,
            ];
    }

    private function formatQueueItem(object $item, Stage $stage): array
    {
        $printCount = (int) ($item->print_count ?? 0);
        $externalClient = $this->externalClientData($item->client_id ?? null);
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
                $this->externalOrderObservation($item->order_id ?? null),
            ])
        );
        $logoUrl = $this->logoUrl();

        return [
            'item_id' => (int) $item->item_id,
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
            'produto' => (string) $item->produto,
            'quantidade' => is_numeric($item->quantidade) ? (float) $item->quantidade : null,
            'etapa_atual' => (string) $stage->stage_name,
            'impresso' => $printCount > 0,
            'impresso_em' => $item->first_printed_at ?? null,
            'ultima_reimpressao_em' => $item->last_reprinted_at ?? null,
            'reimpressoes' => (int) ($item->reprint_count ?? 0),
            'observacoes' => $observacao,
            'observacao' => $observacao,
            'observation' => $observacao,
            'created_at' => $item->created_at,
            'updated_at' => $item->queue_updated_at ?? $item->updated_at,
        ];
    }

    private function formatOrderNumber(object $item): string
    {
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
        return rtrim((string) config('app.url'), '/') . self::DEFAULT_LOGO_PATH;
    }
}
