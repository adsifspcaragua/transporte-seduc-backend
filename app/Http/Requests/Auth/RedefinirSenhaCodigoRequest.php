<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class RedefinirSenhaCodigoRequest extends FormRequest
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
            'login' => ['required', 'string', 'max:255'],
            'codigo' => ['required', 'string', 'regex:/^\d{6}$/'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'login.required' => 'Informe o e-mail ou CPF.',
            'codigo.required' => 'Informe o código.',
            'codigo.regex' => 'O código tem 6 números.',
            'password.min' => 'A nova senha precisa ter pelo menos 8 caracteres.',
            'password.confirmed' => 'A confirmação não confere com a nova senha.',
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'login' => ['description' => 'E-mail ou CPF da conta, o mesmo usado para pedir o código.', 'example' => 'maria@example.com'],
            'codigo' => ['description' => 'Código de 6 dígitos recebido por e-mail ou SMS.', 'example' => '123456'],
            'password' => ['description' => 'Nova senha (mín. 8 caracteres).', 'example' => 'novaSenha123'],
            'password_confirmation' => ['description' => 'Confirmação da nova senha.', 'example' => 'novaSenha123'],
        ];
    }
}
