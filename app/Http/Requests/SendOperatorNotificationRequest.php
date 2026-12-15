<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SendOperatorNotificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'audience' => ['required', Rule::in(['all', 'operator'])],
            'recipient_id' => [
                Rule::requiredIf(fn (): bool => $this->input('audience') === 'operator'),
                'nullable',
                'integer',
                'exists:users,id',
            ],
            'message' => ['required', 'string', 'min:1', 'max:5000'],
            'response_type' => ['required', Rule::in(['ok', 'yes_no'])],
        ];
    }
}
