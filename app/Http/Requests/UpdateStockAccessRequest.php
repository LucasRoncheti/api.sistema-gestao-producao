<?php

namespace App\Http\Requests;

use App\Models\StockSetting;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateStockAccessRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('configureStock') ?? false;
    }

    public function rules(): array
    {
        return [
            'stage_permissions' => ['required_without:responsible_stage_ids', 'array'],
            'stage_permissions.*.stage_id' => ['required', 'integer', 'distinct', 'exists:stages,id'],
            'stage_permissions.*.permissions' => ['sometimes', 'array', 'max:3'],
            'stage_permissions.*.permissions.*' => ['required', Rule::in([
                StockSetting::PERMISSION_VIEW,
                StockSetting::PERMISSION_EDIT,
                StockSetting::PERMISSION_STAGE_LIST,
            ])],
            'stage_permissions.*.permission' => ['sometimes', Rule::in([
                StockSetting::PERMISSION_VIEW,
                StockSetting::PERMISSION_EDIT,
                StockSetting::PERMISSION_STAGE_LIST,
            ])],
            'responsible_stage_ids' => ['required_without:stage_permissions', 'array'],
            'responsible_stage_ids.*' => ['integer', 'distinct', 'exists:stages,id'],
        ];
    }
}
