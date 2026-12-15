<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProductStageQueueUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'stage_queue_id' => [
                'nullable',
                'integer',
                Rule::exists('stage_queues', 'id')->where('active', true),
            ],
            'current_stage_id' => 'nullable|integer|exists:stages,id',
        ];
    }
}
