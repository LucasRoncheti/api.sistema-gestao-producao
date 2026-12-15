<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Stage extends Model
{
    use HasFactory;

    protected $fillable = ['stage_key', 'stage_name', 'active'];

    public function checklistItems(): HasMany
    {
        return $this->hasMany(StageChecklistItem::class)
            ->orderBy('position')
            ->orderBy('id');
    }

    public function stageQueueStages(): HasMany
    {
        return $this->hasMany(StageQueueStage::class);
    }

    public function queues(): BelongsToMany
    {
        return $this->belongsToMany(StageQueue::class, 'stage_queue_stages')
            ->wherePivot('active', true)
            ->where('stages.active', true)
            ->withPivot(['stage_order'])
            ->withTimestamps()
            ->orderBy('stage_queue_stages.stage_order');
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_stages')
            ->wherePivot('active', true)
            ->withPivot(['can_view_new_orders', 'new_order_collaborator_id'])
            ->withTimestamps();
    }

    public function products(): HasMany
    {
        return $this->hasMany(Products::class, 'current_stage_id');
    }
}
