<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/**
 * So a senha atual: desligar a verificacao em duas etapas.
 */
class SenhaAtualRequest extends FormRequest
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
            'password' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'password.required' => 'Confirme com a sua senha.',
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'password' => ['description' => 'Senha atual, para confirmar que é o dono da conta.', 'example' => 'minhaSenha123'],
        ];
    }
}
