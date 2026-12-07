<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Envio pela API REST da Twilio (Messages), sem SDK.
 */
class SmsTwilio implements EnviadorSms
{
    public function __construct(
        private readonly string $sid,
        private readonly string $token,
        private readonly string $remetente,
    ) {}

    public function enviar(string $celular, string $mensagem): void
    {
        if ($this->sid === '' || $this->token === '' || $this->remetente === '') {
            throw new RuntimeException('SMS pela Twilio sem TWILIO_SID, TWILIO_TOKEN ou TWILIO_FROM.');
        }

        Http::asForm()
            ->withBasicAuth($this->sid, $this->token)
            ->timeout(15)
            ->post("https://api.twilio.com/2010-04-01/Accounts/{$this->sid}/Messages.json", [
                'To' => '+55'.$celular,
                'From' => $this->remetente,
                'Body' => $mensagem,
            ])
            ->throw();
    }
}
