<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Products extends Model
{
    use HasFactory;

    protected $table = 'products';

    protected $fillable = [
        'order_id',
        'is_refurbishment',
        'refurbishment_supply_selections',
        'stock_output_recorded_at',
        'product_description',
        'product_quantity',
        'product_image_url',
        'product_status',
        'is_removed',
        'removed_at',
        'current_stage_id',
        'stage_queue_id',
        'product_barcode',
        'external_item_id',
        'external_product_id',
        'external_additional_info',
        'product_notes',
        'admin_paused',
        'admin_pause_reason',
        'admin_paused_at',
    ];

    protected $casts = [
        'product_quantity' => 'decimal:4',
        'is_refurbishment' => 'boolean',
        'refurbishment_supply_selections' => 'array',
        'stock_output_recorded_at' => 'datetime',
        'admin_paused' => 'boolean',
        'admin_paused_at' => 'datetime',
        'is_removed' => 'boolean',
        'removed_at' => 'datetime',
        'external_additional_info' => 'array',
    ];

    public function getProductImageUrlAttribute($value): ?string
    {
        return self::normalizeProductImageUrl($value);
    }

    public static function normalizeProductImageUrl(?string $value): ?string
    {
        $url = trim((string) $value);

        if ($url === '') {
            return null;
        }

        if (preg_match('/^https?:\/\//i', $url)) {
            return $url;
        }

        if (str_starts_with($url, '//')) {
            return 'https:'.$url;
        }

        $baseUrl = trim((string) config('services.external.api_url'));
        if ($baseUrl === '') {
            return $url;
        }

        $parts = parse_url($baseUrl);
        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'] ?? null;

        if (! $host) {
            return $url;
        }

        $origin = $scheme.'://'.$host;

        return $origin.'/'.ltrim($url, '/');
    }

    public $timestamps = true;

    /* =======================================
     | GERAR CODIGO DE BARRAS AUTOMATICAMENTE
      ======================================== */

    protected static function booted()
    {
        static::creating(function ($product) {

            if (! $product->product_barcode) {

                do {
                    $barcode = random_int(1000000000, 9999999999);
                } while (
                    self::where('product_barcode', $barcode)->exists()
                );

                $product->product_barcode = $barcode;
            }
        });
    }

    /* ============================
     | Relacionamentos
      ============================ */

    // Produto pertence a um pedido
    public function order(): BelongsTo
    {
        return $this->belongsTo(Orders::class, 'order_id', 'order_id');
    }

    // Estagio atual do produto
    public function currentStage(): BelongsTo
    {
        return $this->belongsTo(Stage::class, 'current_stage_id');
    }

    public function stageQueue(): BelongsTo
    {
        return $this->belongsTo(StageQueue::class, 'stage_queue_id');
    }

    public function stageLogs(): HasMany
    {
        return $this->hasMany(Stage_log::class, 'product_id');
    }

    public function productionQueues(): HasMany
    {
        return $this->hasMany(ProductionItemQueue::class, 'product_id')
            ->orderBy('position');
    }

    public function stockReservations(): HasMany
    {
        return $this->hasMany(StockReservation::class, 'production_product_id');
    }

    public function variationAllocations(): HasMany
    {
        return $this->hasMany(ProductionProductVariation::class, 'production_product_id');
    }

    public function isCancelled(): bool
    {
        return (string) $this->product_status === 'cancelled' || $this->order?->isCancelled();
    }
}
