<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AcknowledgeProductionChangeAlertsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'alert_ids' => ['required', 'array', 'min:1'],
            'alert_ids.*' => ['required', 'integer', 'distinct', 'exists:production_change_alerts,id'],
        ];
    }
}
