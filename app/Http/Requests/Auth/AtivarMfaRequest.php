<?php

namespace App\Http\Requests\Auth;

use App\Models\CodigoVerificacao;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AtivarMfaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'canal' => ['required', Rule::in(CodigoVerificacao::CANAIS)],
            'telefone' => ['nullable', 'string', 'max:20'],
            'password' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'canal.in' => 'Escolha receber o código por e-mail ou SMS.',
            'password.required' => 'Confirme com a sua senha.',
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'canal' => ['description' => 'Onde receber os códigos de entrada: email ou sms.', 'example' => 'sms'],
            'telefone' => ['description' => 'Celular com DDD, para SMS. Sem ele, vale o celular já confirmado ou o do cadastro de estudante.', 'example' => '12999998888'],
            'password' => ['description' => 'Senha atual, para confirmar que é o dono da conta.', 'example' => 'minhaSenha123'],
        ];
    }
}
