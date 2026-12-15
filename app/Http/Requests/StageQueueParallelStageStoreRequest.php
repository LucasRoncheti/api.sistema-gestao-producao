<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StageQueueParallelStageStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array'],
            'items.*.stage_queue_id' => ['required', 'integer', 'exists:stage_queues,id'],
            'items.*.stage_id' => ['required', 'integer', 'exists:stages,id'],
            'items.*.parallel_start_order' => ['nullable', 'integer', 'min:1'],
            'items.*.parallel_end_order' => ['nullable', 'integer', 'min:1'],
            'items.*.active' => ['required', 'boolean'],
        ];
    }
}
