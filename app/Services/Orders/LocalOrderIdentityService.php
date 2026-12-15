<?php

namespace App\Services\Orders;

use App\Models\Orders;
use Illuminate\Support\Facades\DB;

class LocalOrderIdentityService
{
    public function next(string $type): array
    {
        $counter = DB::table('local_order_sequences')->where('name', $type)->lockForUpdate()->first();
        $current = (int) $counter->value;
        if ($type === 'stock') {
            $current = max($current, (int) Orders::query()->where('order_type', 'stock')->pluck('order_sequence')->map(fn ($value) => (int) $value)->max());
        }
        $sequence = $current + 1;
        DB::table('local_order_sequences')->where('name', $type)->update(['value' => $sequence]);

        return [($type === 'stock' ? 'EST-' : 'PROD-').str_pad((string) $sequence, 6, '0', STR_PAD_LEFT), $sequence];
    }
}
