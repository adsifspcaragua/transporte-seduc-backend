<?php

namespace Tests\Support;

use App\Mail\Seguranca\CodigoVerificacaoMail;
use App\Services\Sms\EnviadorSms;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Assert;

/**
 * Captura os codigos de verificacao enviados nos testes: e-mail pelo
 * Mail::fake e SMS por um enviador falso que guarda as mensagens.
 */
trait CodigosEnviados
{
    protected EnviadorSms $sms;

    protected function capturarCodigos(): void
    {
        Mail::fake();

        $this->sms = new class implements EnviadorSms
        {
            /** @var list<array{celular: string, mensagem: string}> */
            public array $enviados = [];

            public function enviar(string $celular, string $mensagem): void
            {
                $this->enviados[] = ['celular' => $celular, 'mensagem' => $mensagem];
            }
        };
        $this->app->instance(EnviadorSms::class, $this->sms);
    }

    /** O codigo do ultimo e-mail enviado para o endereco. */
    protected function codigoDoEmail(string $email): string
    {
        $codigos = Mail::queued(CodigoVerificacaoMail::class, fn ($mail) => $mail->hasTo($email))
            ->map(fn (CodigoVerificacaoMail $mail) => $mail->codigo);

        Assert::assertNotEmpty($codigos, "Nenhum código enviado para {$email}.");

        return $codigos->last();
    }

    /** O codigo do ultimo SMS enviado para o celular. */
    protected function codigoDoSms(string $celular): string
    {
        $mensagens = array_values(array_filter($this->sms->enviados, fn ($sms) => $sms['celular'] === $celular));

        Assert::assertNotEmpty($mensagens, "Nenhum SMS enviado para {$celular}.");
        $ultima = end($mensagens)['mensagem'];
        Assert::assertMatchesRegularExpression('/^\d{6} /', $ultima);

        return substr($ultima, 0, 6);
    }

    /** Quantos e-mails e SMS de codigo sairam no total. */
    protected function totalDeCodigosEnviados(): int
    {
        return Mail::queued(CodigoVerificacaoMail::class)->count() + count($this->sms->enviados);
    }
}
