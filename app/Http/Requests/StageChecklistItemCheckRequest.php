<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StageChecklistItemCheckRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'is_checked' => ['required', 'boolean'],
        ];
    }
}
