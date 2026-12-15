<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ProductionDeadlineSettingsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'warning_starts_day' => ['required', 'integer', 'between:-365,365', 'lt:late_starts_day'],
            'late_starts_day' => ['required', 'integer', 'between:-365,365'],
        ];
    }
}
