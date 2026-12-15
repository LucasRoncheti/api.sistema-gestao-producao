<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StageChecklistSubmission extends Model
{
    protected $fillable = [
        'stage_log_id',
        'product_id',
        'stage_id',
        'user_id',
        'collaborator_id',
        'collaborator_name',
        'observations',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'completed_at' => 'datetime',
        ];
    }

    public function responses(): HasMany
    {
        return $this->hasMany(StageChecklistResponse::class, 'submission_id');
    }

    public function stageLog(): BelongsTo
    {
        return $this->belongsTo(Stage_log::class, 'stage_log_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Products::class, 'product_id');
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(Stage::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function collaborator(): BelongsTo
    {
        return $this->belongsTo(Collaborator::class);
    }
}
