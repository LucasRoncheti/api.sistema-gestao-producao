<?php

namespace App\Policies;

use App\Models\User;

class LabelPolicy
{
    public function viewProduction(User $user): bool
    {
        return $user->role === 'admin';
    }

    public function registerPrintEvents(User $user): bool
    {
        return $user->role === 'admin';
    }
}

