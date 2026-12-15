<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplyEntry extends Model
{
    protected $fillable = [
        'supply_id',
        'stock_movement_id',
        'supplier_name',
        'supplier_document',
        'invoice_number',
        'invoice_series',
        'invoice_key',
        'invoice_date',
        'received_at',
        'unit_cost',
        'total_cost',
        'purchase_order',
        'batch_number',
        'notes',
    ];

    protected $casts = [
        'invoice_date' => 'date:Y-m-d',
        'received_at' => 'date:Y-m-d',
        'unit_cost' => 'decimal:4',
        'total_cost' => 'decimal:2',
    ];

    public function supply(): BelongsTo
    {
        return $this->belongsTo(Supply::class);
    }

    public function stockMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class);
    }
}
