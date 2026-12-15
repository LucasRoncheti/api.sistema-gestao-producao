<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AcknowledgeProductionOrderAlertsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'alert_ids' => ['required', 'array', 'min:1'],
            'alert_ids.*' => ['required', 'integer', 'distinct', 'exists:production_order_alerts,id'],
            'stage_id' => ['nullable', 'integer', 'exists:stages,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'alert_ids.required' => 'Informe os avisos que foram visualizados.',
            'alert_ids.min' => 'Informe ao menos um aviso para confirmar.',
            'alert_ids.*.exists' => 'Um dos avisos informados não existe mais.',
        ];
    }
}
