<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Stage_log extends Model
{
    protected $table = 'stages_logs';

    protected $fillable = [
        'product_id',
        'production_item_queue_id',
        'stage_id',
        'user_id',
        'started_at',
        'stopped_at',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'stopped_at' => 'datetime',
    ];

    public $timestamps = true;

    public function product(): BelongsTo
    {
        return $this->belongsTo(Products::class, 'product_id');
    }

    public function productionItemQueue(): BelongsTo
    {
        return $this->belongsTo(ProductionItemQueue::class, 'production_item_queue_id');
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(Stage::class, 'stage_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function pauses(): HasMany
    {
        return $this->hasMany(StageLogPause::class, 'stage_log_id');
    }

    public function checklistSubmission(): HasOne
    {
        return $this->hasOne(StageChecklistSubmission::class, 'stage_log_id');
    }
}
