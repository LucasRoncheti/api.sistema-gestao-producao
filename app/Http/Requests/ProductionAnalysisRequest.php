<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProductionAnalysisRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'admin';
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($this->filled('from'), ['after_or_equal:from'])],
            'order_ids' => ['sometimes', 'array', 'min:1', 'max:25'],
            'order_ids.*' => ['required', 'integer', 'distinct', 'exists:orders,id'],
            'product' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(['done', 'in_progress', 'pending', 'cancelled'])],
        ];
    }
}
