<?php

namespace App\Http\Requests\Rifas;

use Illuminate\Foundation\Http\FormRequest;

class StoreRifaRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('create', \App\Models\Rifa::class) ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'atualizar_vendedores' => ['sometimes', 'boolean'],
            'vendedor_ids' => ['sometimes', 'array', 'max:10000'],
            'vendedor_ids.*' => ['integer', 'distinct', \Illuminate\Validation\Rule::exists('members', 'id')->where('status', 'ativo')->whereNull('deleted_at')],
            'department_id' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('departments', 'id')->where('status', 'ativo')->whereNull('deleted_at')],
            'nome' => ['required', 'string', 'max:255'],
            'modelo_cartela' => ['nullable', 'image', 'mimes:jpg,jpeg,png', 'max:5120', 'dimensions:min_width=400,min_height=700,max_width=1800,max_height=3200'],
            'pix_chave' => ['nullable', 'required_with:pix_recebedor', 'string', 'max:255'],
            'pix_recebedor' => ['nullable', 'required_with:pix_chave', 'string', 'max:120'],
            'quantidade_numeros' => ['required', 'integer', 'min:1', 'max:100000'],
            'valor_numero' => ['required', 'numeric', 'min:0.01'],
            'numeros_por_cartela' => ['required', 'integer', 'min:1', 'lte:quantidade_numeros'],
            'data_sorteio' => ['nullable', 'date'],
            'status' => ['required', 'in:ativa,finalizada,cancelada'],
        ];
    }

    public function messages(): array
    {
        return [
            'nome.required' => 'Informe o nome da rifa.',
            'pix_chave.required_with' => 'Informe a chave PIX do recebedor.',
            'pix_recebedor.required_with' => 'Informe o nome do recebedor da chave PIX.',
            'quantidade_numeros.required' => 'Informe a quantidade de números.',
            'valor_numero.required' => 'Informe o valor de cada número.',
            'numeros_por_cartela.required' => 'Informe a quantidade de números por cartela.',
            'status.in' => 'Status inválido para a rifa.',
        ];
    }
}
