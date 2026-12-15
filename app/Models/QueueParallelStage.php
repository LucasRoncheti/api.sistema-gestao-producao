<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QueueParallelStage extends Model
{
    protected $table = 'queue_parallel_stages';

    protected $fillable = [
        'stage_queue_id',
        'stage_id',
        'parallel_start_order',
        'parallel_end_order',
        'active',
    ];

    public function queue(): BelongsTo
    {
        return $this->belongsTo(StageQueue::class, 'stage_queue_id');
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(Stage::class, 'stage_id');
    }
}
