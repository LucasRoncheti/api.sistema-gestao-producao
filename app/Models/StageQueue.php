<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StageQueue extends Model
{
    use HasFactory;

    protected $fillable = ['queue_name', 'queue_notes', 'active'];

    public function stageQueueStages(): HasMany
    {
        return $this->hasMany(StageQueueStage::class);
    }

    public function queueParallelStages(): HasMany
    {
        return $this->hasMany(QueueParallelStage::class, 'stage_queue_id');
    }

    public function stages(): BelongsToMany
    {
        return $this->belongsToMany(Stage::class, 'stage_queue_stages')
            ->wherePivot('active', true)
            ->where('stages.active', true)
            ->withPivot(['stage_order'])
            ->withTimestamps()
            ->orderBy('stage_queue_stages.stage_order');
    }
}
