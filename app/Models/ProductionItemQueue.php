<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductionItemQueue extends Model
{
    protected $fillable = [
        'product_id',
        'stage_queue_id',
        'current_stage_id',
        'position',
        'status',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Products::class, 'product_id');
    }

    public function stageQueue(): BelongsTo
    {
        return $this->belongsTo(StageQueue::class, 'stage_queue_id');
    }

    public function currentStage(): BelongsTo
    {
        return $this->belongsTo(Stage::class, 'current_stage_id');
    }

    public function stageLogs(): HasMany
    {
        return $this->hasMany(Stage_log::class, 'production_item_queue_id');
    }
}
