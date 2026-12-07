<?php

namespace App\Http\Requests\Auth;

use App\Models\CodigoVerificacao;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class EnviarCodigoSenhaRequest extends FormRequest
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
            'canal' => ['required', Rule::in(CodigoVerificacao::CANAIS)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'login.required' => 'Informe o e-mail ou CPF.',
            'canal.in' => 'Escolha receber o código por e-mail ou SMS.',
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'login' => ['description' => 'E-mail ou CPF da conta.', 'example' => 'maria@example.com'],
            'canal' => ['description' => 'Onde receber o código: email ou sms.', 'example' => 'sms'],
        ];
    }
}
