<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\FactoryPanelOrderResource;
use App\Services\FactoryPanel\FactoryPanelService;

class FactoryPanelController extends Controller
{
    public function orders(FactoryPanelService $service)
    {
        return response()->json([
            'updated_at' => now()->toISOString(),
            'orders' => FactoryPanelOrderResource::collection($service->orders())->resolve(),
        ]);
    }

    public function items(FactoryPanelService $service)
    {
        return response()->json([
            'updated_at' => now()->toISOString(),
            'items' => $service->items()->values(),
        ]);
    }
}
