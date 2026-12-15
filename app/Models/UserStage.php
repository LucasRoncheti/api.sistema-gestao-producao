<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserStage extends Model
{
    protected $table = 'user_stages';

    protected $fillable = ['user_id', 'stage_id', 'active', 'can_view_new_orders', 'new_order_collaborator_id'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'can_view_new_orders' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(Stage::class);
    }
}
