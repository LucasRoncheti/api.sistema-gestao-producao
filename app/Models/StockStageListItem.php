<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockStageListItem extends Model
{
    protected $fillable = ['stock_stage_list_id', 'supply_id', 'supply_variation_id', 'position'];

    public function stockStageList(): BelongsTo
    {
        return $this->belongsTo(StockStageList::class);
    }

    public function supply(): BelongsTo
    {
        return $this->belongsTo(Supply::class)->withTrashed();
    }

    public function variation(): BelongsTo
    {
        return $this->belongsTo(SupplyVariation::class, 'supply_variation_id');
    }
}
