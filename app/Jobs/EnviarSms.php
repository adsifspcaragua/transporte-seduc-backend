<?php

namespace App\Jobs;

use App\Services\Sms\EnviadorSms;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Envio de SMS pela fila. Criptografado, para o codigo e o celular nao
 * ficarem legiveis na tabela de jobs.
 */
class EnviarSms implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(
        public string $celular,
        public string $mensagem,
    ) {}

    public function handle(EnviadorSms $sms): void
    {
        $sms->enviar($this->celular, $this->mensagem);
    }
}
