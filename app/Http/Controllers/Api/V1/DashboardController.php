<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProductionDashboardOverviewRequest;
use App\Http\Resources\ProductionDashboardResource;
use App\Services\Dashboard\ProductionDashboardService;
use Illuminate\Http\JsonResponse;

class DashboardController extends Controller
{
    public function __construct(private readonly ProductionDashboardService $dashboardService)
    {
    }

    public function production(ProductionDashboardOverviewRequest $request): JsonResponse
    {
        $payload = $this->dashboardService->build($request->validated());

        return response()->json(new ProductionDashboardResource($payload));
    }
}
