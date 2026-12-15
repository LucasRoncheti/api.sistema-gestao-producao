<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductionDashboardResource extends JsonResource
{
    public static $wrap = null;
    public function toArray(Request $request): array
    {
        return [
            'summary' => $this->resource['summary'] ?? [],
            'pipeline' => $this->resource['pipeline'] ?? [],
            'alerts' => $this->resource['alerts'] ?? [],
            'charts' => $this->resource['charts'] ?? [],
            'recent_activity' => $this->resource['recent_activity'] ?? [],
            'operator_ranking' => $this->resource['operator_ranking'] ?? [],
            'meta' => $this->resource['meta'] ?? [],
        ];
    }
}

