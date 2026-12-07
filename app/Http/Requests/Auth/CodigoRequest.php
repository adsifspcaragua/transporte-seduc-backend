<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/**
 * So o codigo de 6 digitos: confirmar a verificacao em duas etapas.
 */
class CodigoRequest extends FormRequest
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
            'codigo' => ['required', 'string', 'regex:/^\d{6}$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'codigo.required' => 'Informe o código.',
            'codigo.regex' => 'O código tem 6 números.',
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'codigo' => ['description' => 'Código de 6 dígitos recebido por e-mail ou SMS.', 'example' => '123456'],
        ];
    }
}
