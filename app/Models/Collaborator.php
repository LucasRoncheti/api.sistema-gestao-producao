<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Collaborator extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'function', 'function_id', 'pattern_hash', 'active'];

    protected $hidden = ['pattern_hash'];

    protected $casts = ['active' => 'boolean'];

    public function functionRef(): BelongsTo
    {
        return $this->belongsTo(CollaboratorFunction::class, 'function_id');
    }
}
