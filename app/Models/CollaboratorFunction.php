<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CollaboratorFunction extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'active'];

    protected $casts = ['active' => 'boolean'];

    public function collaborators(): HasMany
    {
        return $this->hasMany(Collaborator::class, 'function_id');
    }
}
