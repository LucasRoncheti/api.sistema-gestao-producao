<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStockStageListItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('configureStock') ?? false;
    }

    public function rules(): array
    {
        return [
            'supply_id' => ['required', 'integer', 'exists:supplies,id'],
            'supply_variation_id' => [
                'required',
                'integer',
                Rule::exists('supply_variations', 'id')->where(fn ($query) => $query->where('supply_id', $this->integer('supply_id'))->where('status', 'active')
                ),
                Rule::unique('stock_stage_list_items', 'supply_variation_id')
                    ->where('stock_stage_list_id', $this->route('stockStageList')?->id),
            ],
        ];
    }
}
