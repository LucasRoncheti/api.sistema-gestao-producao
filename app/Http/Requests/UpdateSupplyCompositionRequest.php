<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSupplyCompositionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $supplyId = $this->route('supply')?->id;

        return [
            'output_supply_variation_id' => ['nullable', 'integer', 'exists:supply_variations,id'],
            'items' => ['present', 'array', 'max:100'],
            'items.*.supply_id' => ['required', 'integer', 'distinct', 'exists:supplies,id'],
            'items.*.supply_variation_id' => ['nullable', 'integer', 'distinct', 'exists:supply_variations,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'items.*.pieces' => ['nullable', 'array', 'max:100'],
            'items.*.pieces.*.height_cm' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'items.*.pieces.*.width_cm' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'items.*.pieces.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'items.*.share_with_all_variations' => ['sometimes', 'boolean'],
            'items.*.use_same_values' => ['sometimes', 'boolean'],
            'items.*.shared_values' => ['nullable', 'array', 'max:100'],
            'items.*.shared_values.*.target_variation_id' => ['required', 'integer', 'distinct', Rule::exists('supply_variations', 'id')->where('supply_id', $supplyId)->where('status', 'active')],
            'items.*.shared_values.*.supply_variation_id' => ['nullable', 'integer', Rule::exists('supply_variations', 'id')->where('status', 'active')],
            'items.*.shared_values.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'items.*.shared_values.*.pieces' => ['nullable', 'array', 'max:100'],
            'items.*.shared_values.*.pieces.*.height_cm' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'items.*.shared_values.*.pieces.*.width_cm' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'items.*.shared_values.*.pieces.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
        ];
    }
}
