<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UploadProdutoVhsysImageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096']];
    }

    public function messages(): array
    {
        return [
            'image.required' => 'Selecione uma imagem do produto.',
            'image.image' => 'O arquivo deve ser uma imagem válida.',
            'image.mimes' => 'Envie uma imagem JPG, PNG ou WebP.',
            'image.max' => 'A imagem deve ter no máximo 4 MB.',
        ];
    }
}
