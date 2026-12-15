<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProfileRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $normalized = [];
        foreach (['cpf', 'telefone'] as $field) {
            $value = $this->input($field);
            if (is_string($value) && preg_match('/^[0-9.() \-]+$/D', $value)) {
                $normalized[$field] = preg_replace('/\D/', '', $value);
            }
        }
        if (is_string($this->input('email'))) {
            $normalized['email'] = mb_strtolower($this->input('email'));
        }
        $this->merge($normalized);
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'cpf' => ['sometimes', 'required', 'string', 'digits:11'],
            'data_nascimento' => ['sometimes', 'required', 'date_format:Y-m-d', 'before:today', 'after_or_equal:1900-01-01'],
            'email' => ['sometimes', 'required', 'email:rfc', 'max:255'],
            'telefone' => ['sometimes', 'required', 'string', 'regex:/^[1-9]{2}9\d{8}$/D'],
            'matricula' => ['sometimes', 'required', 'integer', 'between:1,2147483647'],
            'instituicao_id' => ['sometimes', 'required', 'integer', 'exists:instituicoes,id'],
            'course' => ['sometimes', 'required', 'string', 'max:255'],
            'semester' => ['sometimes', 'required', 'string', 'max:255'],
            'endereco' => ['sometimes', 'required', 'string', 'max:255'],
            'current_password' => ['sometimes', 'required', 'string', 'max:255'],
            'email_code' => ['sometimes', 'required', 'digits:6'],
            'telefone_code' => ['sometimes', 'required', 'digits:6'],
        ];
    }

    public function messages(): array
    {
        return [
            'required' => 'Preencha este campo.',
            'string' => 'Informe um texto válido.',
            'max' => 'Este campo aceita até :max caracteres.',
            'cpf.digits' => 'Informe um CPF com 11 dígitos.',
            'data_nascimento.*' => 'Informe uma data de nascimento válida, anterior a hoje.',
            'email.email' => 'Informe um e-mail válido.',
            'telefone.regex' => 'Informe um celular brasileiro com DDD.',
            'matricula.*' => 'Informe uma matrícula numérica válida.',
            'instituicao_id.*' => 'Selecione uma instituição válida.',
            '*.digits' => 'Informe o código de seis dígitos.',
        ];
    }
}
