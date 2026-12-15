<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StageQueueStage extends Model
{
    protected $table = 'stage_queue_stages';

    protected $fillable = ['stage_queue_id', 'stage_id', 'stage_order', 'active'];

    public function queue(): BelongsTo
    {
        return $this->belongsTo(StageQueue::class, 'stage_queue_id');
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(Stage::class, 'stage_id');
    }
}
