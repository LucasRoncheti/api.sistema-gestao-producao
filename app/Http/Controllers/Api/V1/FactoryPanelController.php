<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\FactoryPanelAnnouncementRequest;
use App\Http\Resources\FactoryPanelOrderResource;
use App\Models\FactoryPanelSetting;
use App\Services\FactoryPanel\FactoryPanelService;
use Illuminate\Http\JsonResponse;

class FactoryPanelController extends Controller
{
    public function orders(FactoryPanelService $service)
    {
        return response()->json([
            'updated_at' => now()->toISOString(),
            'orders' => FactoryPanelOrderResource::collection($service->orders())->resolve(),
        ]);
    }

    public function operatorOrders(FactoryPanelService $service): JsonResponse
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
            'panel_message' => $this->announcement(),
            'items' => $service->items()->values(),
        ]);
    }

    public function showAnnouncement(): JsonResponse
    {
        return response()->json([
            'announcement' => $this->announcement(),
        ]);
    }

    public function updateAnnouncement(FactoryPanelAnnouncementRequest $request): JsonResponse
    {
        $announcement = trim((string) $request->validated('announcement', ''));
        $setting = FactoryPanelSetting::query()->firstOrCreate(['id' => 1]);
        $setting->update(['announcement' => $announcement !== '' ? $announcement : null]);

        return response()->json([
            'message' => 'Mensagem do painel atualizada.',
            'announcement' => $setting->announcement,
        ]);
    }

    private function announcement(): ?string
    {
        return FactoryPanelSetting::query()->value('announcement');
    }
}
