<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Logs extends Model
{
    use HasFactory;

    // nome da tabela (opcional, so se nao seguir o padrao)
    protected $table = 'logs';

    // campos que podem ser preenchidos via create() ou update()
    protected $fillable = [
        'created_at',
        'type',
        'event_key',
        'user',
        'user_id',
        'collaborator_id',
        'collaborator_name',
        'stage_id',
        'stage_name',
        'order_record_id',
        'order_number',
        'order_sequence',
        'client_name',
        'product_item_id',
        'product_name',
        'message',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    // desativa os timestamps automaticos (created_at e updated_at)
    public $timestamps = false;

    public function userRef(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
