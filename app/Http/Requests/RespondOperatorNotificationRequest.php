<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RespondOperatorNotificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'response' => ['required', Rule::in(['ok', 'yes', 'no'])],
            'stage_id' => ['required', 'integer', 'exists:stages,id'],
        ];
    }
}
