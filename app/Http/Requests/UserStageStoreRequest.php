<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UserStageStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'stage_id' => ['required', 'integer', 'exists:stages,id'],
        ];
    }
}
