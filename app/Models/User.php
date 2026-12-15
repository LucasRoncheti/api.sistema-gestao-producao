<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

  
    protected $fillable = [
        'name',
        'login',    
        'password',
        'role', 
        'barcode',
        'status',
        'updates'
    ];

 
    protected $hidden = [
        'password',
        'remember_token',
    ];


    protected function casts(): array
    {
        return [
            'password' => 'hashed',
        ];
    }

    public function stages(): BelongsToMany
    {
        return $this->belongsToMany(Stage::class, 'user_stages')
            ->wherePivot('active', true)
            ->where('stages.active', true)
            ->withTimestamps();
    }
}
