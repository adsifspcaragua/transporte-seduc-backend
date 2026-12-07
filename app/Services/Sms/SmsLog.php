<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Log;

/**
 * Desenvolvimento e demonstracao: o SMS vai para o log em vez do celular,
 * como o MAIL_MAILER=log faz com o e-mail.
 */
class SmsLog implements EnviadorSms
{
    public function enviar(string $celular, string $mensagem): void
    {
        Log::channel(config('sms.log.canal'))->notice('SMS para '.$celular.': '.$mensagem);
    }
}
