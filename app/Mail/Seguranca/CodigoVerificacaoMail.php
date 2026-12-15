<?php

namespace App\Mail\Seguranca;

use App\Models\CodigoVerificacao;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Codigo de verificacao da conta. Criptografado na fila, para o codigo nao
 * ficar legivel na tabela de jobs.
 */
class CodigoVerificacaoMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $codigo,
        public string $finalidade,
        public int $validadeMinutos,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: match ($this->finalidade) {
                CodigoVerificacao::ALTERAR_EMAIL => 'Confirme o novo e-mail da sua conta UNIBUS',
                CodigoVerificacao::REDEFINIR_SENHA => 'Código para redefinir sua senha',
                CodigoVerificacao::ATIVAR_MFA => 'Código para ativar a verificação em duas etapas',
                default => 'Seu código de acesso ao sistema',
            },
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.seguranca.codigo',
            with: [
                'acao' => match ($this->finalidade) {
                    CodigoVerificacao::ALTERAR_EMAIL => 'confirmar seu novo e-mail',
                    CodigoVerificacao::REDEFINIR_SENHA => 'criar uma nova senha',
                    CodigoVerificacao::ATIVAR_MFA => 'ativar a verificação em duas etapas',
                    default => 'concluir a entrada no sistema',
                },
            ],
        );
    }
}
