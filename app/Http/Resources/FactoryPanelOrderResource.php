<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FactoryPanelOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource['id'],
            'order_id' => $this->resource['order_id'],
            'delivery_deadline' => $this->resource['delivery_deadline'],
            'numero' => $this->resource['numero'],
            'cliente' => $this->resource['cliente'],
            'etapa_atual' => $this->resource['etapa_atual'],
            'etapa_atual_display' => $this->resource['etapa_atual_display'],
            'prioridade' => $this->resource['prioridade'],
            'prioridade_display' => $this->resource['prioridade_display'],
            'status' => $this->resource['status'],
            'status_display' => $this->resource['status_display'],
            'entrada_em' => $this->resource['entrada_em'],
            'total_itens' => $this->resource['total_itens'],
            'itens_em_producao' => $this->resource['itens_em_producao'],
            'items' => $this->resource['items'] ?? [],
        ];
    }
}
