<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StageStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'stage_key' => ['required', 'string', 'max:255', 'unique:stages,stage_key'],
            'stage_name' => ['required', 'string', 'max:255'],
        ];
    }
}
