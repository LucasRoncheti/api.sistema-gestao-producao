<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockStageList extends Model
{
    protected $fillable = ['stage_id', 'name', 'position', 'active', 'created_by', 'updated_by'];

    protected $casts = ['active' => 'boolean'];

    public function stage(): BelongsTo
    {
        return $this->belongsTo(Stage::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockStageListItem::class)->orderBy('position')->orderBy('id');
    }
}
