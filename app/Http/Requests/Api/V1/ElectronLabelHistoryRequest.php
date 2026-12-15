<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class ElectronLabelHistoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Segue o acesso público já utilizado pelo consumidor Electron.
        return true;
    }

    public function rules(): array
    {
        return [
            'client' => ['nullable', 'string', 'max:120'],
            'order' => ['nullable', 'string', 'max:120'],
            'product' => ['nullable', 'string', 'max:255'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
