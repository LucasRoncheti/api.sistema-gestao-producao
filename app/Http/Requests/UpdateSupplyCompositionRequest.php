<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSupplyCompositionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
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
        ];
    }
}
