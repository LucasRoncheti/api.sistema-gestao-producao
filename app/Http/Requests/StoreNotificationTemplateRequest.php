<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreNotificationTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'message' => ['required', 'string', 'min:1', 'max:5000'],
            'audience' => ['required', Rule::in(['all', 'operator'])],
            'recipient_id' => [
                Rule::requiredIf(fn (): bool => $this->input('audience') === 'operator'),
                'nullable',
                'integer',
                'exists:users,id',
            ],
            'response_type' => ['required', Rule::in(['ok', 'yes_no'])],
            'weekdays' => ['required', 'array', 'min:1'],
            'weekdays.*' => ['required', 'integer', 'distinct', 'between:1,7'],
            'send_time' => ['required', 'date_format:H:i'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
        ];
    }
}
