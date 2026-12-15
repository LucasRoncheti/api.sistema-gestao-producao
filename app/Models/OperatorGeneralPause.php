<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OperatorGeneralPause extends Model
{
    protected $table = 'operator_general_pauses';

    protected $fillable = [
        'user_id',
        'pause_type',
        'reason',
        'started_at',
        'ended_at',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function pauses(): HasMany
    {
        return $this->hasMany(StageLogPause::class, 'operator_general_pause_id');
    }
}
