<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreLocalCustomerOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->role === 'admin';
    }

    public function rules(): array
    {
        return [
            'request_key' => ['required', 'uuid'],
            'order_kind' => ['sometimes', Rule::in(['production', 'stock', 'refurbishment'])],
            'immediate' => ['sometimes', 'boolean'],
            'client_id' => ['nullable', 'required_unless:order_kind,stock', 'integer', 'min:1'],
            'order_date' => ['required', 'date_format:Y-m-d'],
            'order_notes' => ['nullable', 'string', 'max:2000'],
            'carrier_name' => ['nullable', 'string', 'max:255'],
            'order_total' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'production_priority' => ['nullable', 'integer', Rule::in([1, 2, 3])],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.catalog_product_id' => ['required', 'integer', Rule::exists('produtos_vhsys', 'id')->where('ativo', true)->where('stock_type', 'product')->whereNull('deleted_at')],
            'items.*.product_variation_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.stage_queue_id' => ['required', 'integer', Rule::exists('stage_queues', 'id')->where('active', true)],
            'items.*.notes' => ['nullable', 'string', 'max:2000'],
            'items.*.is_refurbishment' => ['sometimes', 'boolean'],
            'items.*.refurbishment_supply_variation_ids' => ['present_if:items.*.is_refurbishment,true', 'array', 'max:500'],
            'items.*.refurbishment_supply_variation_ids.*' => ['integer', 'min:1'],
        ];
    }
}
