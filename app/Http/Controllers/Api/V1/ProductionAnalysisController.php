<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProductionAnalysisRequest;
use App\Services\Dashboard\ProductionAnalysisService;
use Illuminate\Http\JsonResponse;

class ProductionAnalysisController extends Controller
{
    public function __invoke(ProductionAnalysisRequest $request, ProductionAnalysisService $service): JsonResponse
    {
        return response()->json(['data' => $service->build($request->validated())]);
    }
}
