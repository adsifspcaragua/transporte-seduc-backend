<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * O e-mail de senha do Laravel e o mesmo do "esqueci a senha" e do convite da
 * conta do estudante: tem que sair em portugues.
 */
class EmailSenhaEmPortuguesTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_de_definir_senha_sai_em_portugues(): void
    {
        app()->setLocale('pt_BR');
        $mensagem = (new ResetPassword('token-de-teste'))->toMail(User::factory()->create());

        $this->assertSame('Defina sua senha do UNIBUS', $mensagem->subject);
        $this->assertSame('Definir senha', $mensagem->actionText);
        $this->assertSame('Olá!', __('Hello!'));
        $this->assertStringStartsWith('Recebemos um pedido para definir a senha', $mensagem->introLines[0]);
    }
}
