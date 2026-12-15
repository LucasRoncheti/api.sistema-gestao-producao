<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdjustStockStageListItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'new_quantity' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            'quantity_unit' => ['sometimes', Rule::in(['stock_unit', 'linear_meter'])],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }
}
