<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StageQueueStageStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'stage_id' => ['required', 'integer', 'exists:stages,id'],
            'stage_order' => ['required', 'integer', 'min:1'],
        ];
    }
}
