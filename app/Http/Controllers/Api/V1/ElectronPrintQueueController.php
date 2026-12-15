<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ElectronLabelHistoryRequest;
use App\Services\Electron\LabelPrintQueueService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ElectronPrintQueueController extends Controller
{
    public function __construct(private readonly LabelPrintQueueService $labelPrintQueueService) {}

    public function labels(): JsonResponse
    {
        $packagingStage = $this->labelPrintQueueService->findPackagingStage();

        if (! $packagingStage) {
            return response()->json([
                'success' => false,
                'message' => 'Etapa de embalagem nao encontrada no fluxo de producao.',
                'data' => [],
            ]);
        }

        $items = $this->labelPrintQueueService->listItemsForStage($packagingStage);

        return response()->json([
            'success' => true,
            'message' => $items->isEmpty()
                ? 'Nenhum item na fila de impressao.'
                : 'Fila de impressao carregada com sucesso.',
            'data' => $items,
        ]);
    }

    public function history(ElectronLabelHistoryRequest $request): JsonResponse
    {
        $page = $this->labelPrintQueueService->listHistory($request->validated());

        return response()->json([
            'success' => true,
            'message' => $page->isEmpty() ? 'Nenhum pedido encontrado.' : 'Histórico de etiquetas carregado.',
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function markPrinted(Request $request, int $itemId, bool $fromHistory = false): JsonResponse
    {
        $payload = $request->validate([
            'printer_name' => ['nullable', 'string', 'max:255'],
        ]);

        $result = $this->labelPrintQueueService->markPrinted($itemId, $payload['printer_name'] ?? null, $fromHistory);

        if (! $result) {
            return response()->json([
                'success' => false,
                'message' => $fromHistory ? 'Pedido não encontrado.' : 'Item nao encontrado na etapa de embalagem.',
                'data' => [],
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Etiqueta marcada como impressa com sucesso.',
            'data' => $result,
        ]);
    }

    public function reprint(Request $request, int $itemId, bool $fromHistory = false): JsonResponse
    {
        $payload = $request->validate([
            'printer_name' => ['nullable', 'string', 'max:255'],
        ]);

        $result = $this->labelPrintQueueService->registerReprint($itemId, $payload['printer_name'] ?? null, $fromHistory);

        if (! $result) {
            return response()->json([
                'success' => false,
                'message' => $fromHistory ? 'Pedido não encontrado.' : 'Item nao encontrado na etapa de embalagem.',
                'data' => [],
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Reimpressao registrada com sucesso.',
            'data' => $result,
        ]);
    }
}
