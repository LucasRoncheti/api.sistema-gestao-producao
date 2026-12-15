<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StageUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $stageId = $this->route('stage')?->id;

        return [
            'stage_key' => ['sometimes', 'string', 'max:255', 'unique:stages,stage_key,'.$stageId],
            'stage_name' => ['sometimes', 'string', 'max:255'],
        ];
    }
}
