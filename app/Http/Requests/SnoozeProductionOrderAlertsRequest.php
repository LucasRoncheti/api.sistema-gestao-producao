<?php

namespace App\Http\Requests;

class SnoozeProductionOrderAlertsRequest extends AcknowledgeProductionOrderAlertsRequest
{
    public function rules(): array
    {
        return [
            'alert_ids' => ['required', 'array', 'min:1'],
            'alert_ids.*' => ['required', 'integer', 'distinct', 'exists:production_order_alerts,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'alert_ids.required' => 'Informe os avisos que deseja ocultar da TV temporariamente.',
            'alert_ids.*.exists' => 'Um dos avisos informados não existe mais.',
        ];
    }
}
