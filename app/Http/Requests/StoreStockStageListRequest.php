<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreStockStageListRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('configureStock') ?? false;
    }

    public function rules(): array
    {
        return [
            'stage_id' => ['required', 'integer', 'exists:stages,id'],
            'name' => ['required', 'string', 'max:120'],
        ];
    }
}
