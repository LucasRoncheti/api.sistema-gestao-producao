<?php

namespace App\Services\Audit;

use App\Models\Collaborator;
use App\Models\Logs;
use App\Models\Orders;
use App\Models\Products;
use App\Models\Stage;
use App\Models\User;
use Illuminate\Support\Str;

class OperatorActivityLogger
{
    public function record(
        User $user,
        string $eventKey,
        string $message,
        ?Products $product = null,
        ?Stage $stage = null,
        ?Collaborator $collaborator = null,
        string $type = 'operator_activity',
        ?Orders $order = null,
    ): Logs {
        $product?->loadMissing('order');
        $order ??= $product?->order;
        $productName = $product?->product_description;

        if (! $product && $order) {
            $order->loadMissing('products:id,order_id,product_description');
            $productName = $order->products
                ->map(fn (Products $item): string => "ID {$item->id} — {$item->product_description}")
                ->implode('; ');
        }

        // O limite da coluna inclui as reticências e conta caracteres, não largura visual.
        if ($productName !== null && Str::length($productName) > 255) {
            $productName = Str::substr($productName, 0, 252).'...';
        }

        return Logs::query()->create([
            'type' => $type,
            'event_key' => $eventKey,
            'user' => $user->name,
            'user_id' => $user->id,
            'collaborator_id' => $collaborator?->id,
            'collaborator_name' => $collaborator?->name,
            'stage_id' => $stage?->id,
            'stage_name' => $stage?->stage_name,
            'order_record_id' => $order?->id,
            'order_number' => $order?->order_id ?? $product?->order_id,
            'order_sequence' => $order?->order_sequence,
            'client_name' => $order?->client_name,
            'product_item_id' => $product?->id,
            'product_name' => $productName ?: null,
            'message' => $message,
        ]);
    }
}
