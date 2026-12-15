<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProdutoVhsysRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['id_categoria', 'fornecedor_produto_id'] as $field) {
            if (in_array($this->input($field), [0, '0'], true)) {
                $this->merge([$field => null]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'desc_produto' => ['required', 'string', 'max:255'],
            'cod_produto' => ['nullable', 'string', 'max:100'],
            'id_categoria' => ['nullable', 'integer', 'min:1'],
            'marca_produto' => ['nullable', 'string', 'max:100'],
            'fornecedor_produto' => ['nullable', 'string', 'max:255'],
            'fornecedor_produto_id' => ['nullable', 'integer', 'min:1'],
            'minimo_produto' => ['nullable', 'numeric', 'min:0'],
            'maximo_produto' => ['nullable', 'numeric', 'min:0'],
            'estoque_produto' => ['nullable', 'numeric'],
            'unidade_produto' => ['nullable', 'string', 'max:20'],
            'valor_produto' => ['nullable', 'numeric', 'min:0'],
            'valor_custo_produto' => ['nullable', 'numeric', 'min:0'],
            'peso_produto' => ['nullable', 'numeric', 'min:0'],
            'peso_liq_produto' => ['nullable', 'numeric', 'min:0'],
            'icms_produto' => ['nullable', 'numeric', 'min:0'],
            'ipi_produto' => ['nullable', 'numeric', 'min:0'],
            'pis_produto' => ['nullable', 'numeric', 'min:0'],
            'cofins_produto' => ['nullable', 'numeric', 'min:0'],
            'unidade_tributavel' => ['nullable', 'string', 'max:20'],
            'beneficio_fiscal' => ['nullable', 'string', 'max:50'],
            'origem_produto' => ['nullable', 'integer', 'min:0', 'max:8'],
            'codigo_barra_produto' => ['nullable', 'string', 'max:50'],
            'ncm_produto' => ['nullable', 'string', 'max:20'],
            'cest_produto' => ['nullable', 'string', 'max:20'],
            'obs_produto' => ['nullable', 'string', 'max:5000'],
            'tipo_produto' => ['nullable', 'string', 'max:50'],
            'kit_produto' => ['nullable', 'in:Sim,Nao'],
            'status_produto' => ['required', 'in:Ativo,Inativo'],
        ];
    }

    public function messages(): array
    {
        return [
            'fornecedor_produto_id.min' => 'O ID do fornecedor deve ser positivo ou ficar vazio.',
            'fornecedor_produto_id.integer' => 'Informe um ID de fornecedor inteiro.',
            'id_categoria.min' => 'O ID da categoria deve ser positivo ou ficar vazio.',
            'id_categoria.integer' => 'Informe um ID de categoria inteiro.',
        ];
    }
}
