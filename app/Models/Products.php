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
        'product_description',
        'product_status',
        'current_stage_id',
        'stage_queue_id',
        'product_barcode',
        'external_item_id',
        'external_product_id',
        'product_notes'
    ];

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
}
