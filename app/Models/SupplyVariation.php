<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupplyVariation extends Model
{
    protected $fillable = ['supply_id', 'name', 'sku', 'unit_measure', 'attributes', 'current_stock', 'minimum_stock', 'status', 'thumbnail_path', 'notes', 'is_default'];

    protected $casts = ['attributes' => 'array', 'current_stock' => 'decimal:4', 'minimum_stock' => 'decimal:4', 'is_default' => 'boolean'];

    public function supply(): BelongsTo
    {
        return $this->belongsTo(Supply::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(StockReservation::class);
    }
}
