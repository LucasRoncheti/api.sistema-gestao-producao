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
        'updates',
        'pin_hash',
        'pin_login_enabled',
        'operator_route',
        'last_pin_login_at',
        'pin_failed_attempts',
        'locked_until',
    ];

 
    protected $hidden = [
        'password',
        'pin_hash',
        'pin_failed_attempts',
        'locked_until',
        'remember_token',
    ];


    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'pin_login_enabled' => 'boolean',
            'last_pin_login_at' => 'datetime',
            'locked_until' => 'datetime',
        ];
    }

    public function stages(): BelongsToMany
    {
        return $this->belongsToMany(Stage::class, 'user_stages')
            ->wherePivot('active', true)
            ->where('stages.active', true)
            ->withPivot(['can_view_new_orders', 'new_order_collaborator_id'])
            ->withTimestamps();
    }
}
