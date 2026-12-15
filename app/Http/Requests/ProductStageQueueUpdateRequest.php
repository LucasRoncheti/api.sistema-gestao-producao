<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ProductStageQueueUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'stage_queue_id' => 'nullable|integer|exists:stage_queues,id',
            'current_stage_id' => 'nullable|integer|exists:stages,id',
        ];
    }

    
}   
