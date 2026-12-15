<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProductionDashboardOverviewRequest;
use App\Http\Requests\ProductionOutputReportRequest;
use App\Http\Resources\ProductionDashboardResource;
use App\Services\Dashboard\ProductionDashboardService;
use App\Services\Dashboard\ProductionOutputReportService;
use Illuminate\Http\JsonResponse;

class DashboardController extends Controller
{
    public function __construct(
        private readonly ProductionDashboardService $dashboardService,
        private readonly ProductionOutputReportService $productionOutputReportService,
    ) {}

    public function production(ProductionDashboardOverviewRequest $request): JsonResponse
    {
        $payload = $this->dashboardService->build($request->validated());

        return response()->json(new ProductionDashboardResource($payload));
    }

    public function productionOutput(ProductionOutputReportRequest $request): JsonResponse
    {
        $days = (int) ($request->validated('days') ?? 30);

        return response()->json([
            'data' => $this->productionOutputReportService->build($days),
        ]);
    }
}
