<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserStageNewOrderVisibilityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'enabled' => ['required', 'boolean'],
            'collaborator_id' => [
                'nullable', 'required_if:enabled,true', 'integer',
                Rule::exists('collaborators', 'id')->where('active', true),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'collaborator_id.required_if' => 'Selecione o colaborador autorizado a assinar a ciência dos pedidos.',
            'collaborator_id.exists' => 'Selecione um colaborador ativo para assinar a ciência dos pedidos.',
        ];
    }
}
