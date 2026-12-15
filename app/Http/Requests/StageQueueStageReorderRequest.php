<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StageQueueStageReorderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1'],
            'items.*.stage_id' => ['required', 'integer', 'exists:stages,id'],
            'items.*.stage_order' => ['required', 'integer', 'min:1'],
        ];
    }
}
