<?php

namespace App\Http\Requests;

use App\Models\StockSetting;
use Illuminate\Foundation\Http\FormRequest;

class StoreSupplyEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return StockSetting::current()->userCanManage($this->user());
    }

    public function rules(): array
    {
        return [
            'variation_id' => ['nullable', 'integer', 'exists:supply_variations,id'],
            'quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'consume_components' => ['sometimes', 'boolean'],
            'supplier_name' => ['nullable', 'string', 'max:255'],
            'supplier_document' => ['nullable', 'string', 'max:30'],
            'invoice_number' => ['nullable', 'string', 'max:60'],
            'invoice_series' => ['nullable', 'string', 'max:30'],
            'invoice_key' => ['nullable', 'digits:44'],
            'invoice_date' => ['nullable', 'date'],
            'received_at' => ['required', 'date'],
            'unit_cost' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
            'purchase_order' => ['nullable', 'string', 'max:60'],
            'batch_number' => ['nullable', 'string', 'max:60'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    public function messages(): array
    {
        return [
            'invoice_key.digits' => 'A chave da nota fiscal deve conter exatamente 44 dígitos.',
        ];
    }
}
