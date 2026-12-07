<?php

namespace App\Services\Sms;

/**
 * Quem entrega o SMS. O provedor e escolhido em config/sms.php; os codigos
 * nao dependem de qual e.
 */
interface EnviadorSms
{
    /**
     * @param  string  $celular  So digitos, DDD + numero (11 digitos).
     */
    public function enviar(string $celular, string $mensagem): void;
}
