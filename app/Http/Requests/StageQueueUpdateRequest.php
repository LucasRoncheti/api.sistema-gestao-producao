<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StageQueueUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'queue_name' => ['sometimes', 'string', 'max:255'],
            'queue_notes' => ['nullable', 'string', 'max:255'],
        ];
    }
}
