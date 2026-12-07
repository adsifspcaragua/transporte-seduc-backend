<?php

namespace App\Support;

/**
 * E-mail e celular como aparecem para quem pede um codigo: o bastante para o
 * dono reconhecer, pouco para os outros.
 */
class Contato
{
    /**
     * Celular brasileiro so com digitos (DDD + 9 + 8 digitos), ou null se o
     * texto nao for um celular. Aceita +55, espacos, parenteses e traco.
     */
    public static function celular(?string $texto): ?string
    {
        $digitos = preg_replace('/\D/', '', (string) $texto);

        if (strlen($digitos) === 13 && str_starts_with($digitos, '55')) {
            $digitos = substr($digitos, 2);
        }

        return preg_match('/^[1-9]{2}9\d{8}$/', $digitos) ? $digitos : null;
    }

    /** an***@g***.com */
    public static function mascararEmail(string $email): string
    {
        [$usuario, $dominio] = array_pad(explode('@', $email, 2), 2, '');
        $final = str_contains($dominio, '.') ? substr($dominio, strrpos($dominio, '.')) : '';

        return mb_substr($usuario, 0, 2).'***@'.mb_substr($dominio, 0, 1).'***'.$final;
    }

    /** (12) 9****-1234 */
    public static function mascararCelular(string $celular): string
    {
        return '('.substr($celular, 0, 2).') 9****-'.substr($celular, -4);
    }
}
