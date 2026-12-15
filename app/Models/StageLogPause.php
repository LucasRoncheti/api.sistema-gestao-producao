<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StageLogPause extends Model
{
    protected $table = 'stage_log_pauses';

    protected $fillable = [
        'stage_log_id',
        'user_id',
        'operator_general_pause_id',
        'pause_scope',
        'pause_type',
        'reason',
        'paused_at',
        'resumed_at',
    ];

    protected $casts = [
        'paused_at' => 'datetime',
        'resumed_at' => 'datetime',
    ];

    public function stageLog(): BelongsTo
    {
        return $this->belongsTo(Stage_log::class, 'stage_log_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
