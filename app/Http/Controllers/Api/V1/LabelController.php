<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\RegisterLabelPrintEventsRequest;
use App\Services\LabelService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class LabelController extends Controller
{
    public function __construct(private readonly LabelService $labelService)
    {
    }

    public function production(Request $request): JsonResponse
    {
        Gate::authorize('viewProductionLabels');

        $labels = $this->labelService->listProductionLabels();

        return response()->json([
            'status' => 'success',
            'data' => $labels,
        ]);
    }

    public function storePrintEvents(RegisterLabelPrintEventsRequest $request): JsonResponse
    {
        Gate::authorize('registerLabelPrintEvents');

        $processed = $this->labelService->registerPrintEvents(
            $request->validated('items'),
            $request->user()?->id
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Eventos de impressão registrados com sucesso.',
            'data' => [
                'processed' => $processed,
            ],
        ], 201);
    }
}
