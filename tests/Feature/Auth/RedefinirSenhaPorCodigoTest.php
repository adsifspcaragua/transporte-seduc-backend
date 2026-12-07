<?php

namespace Tests\Feature\Auth;

use App\Models\Estudante;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\Support\CodigosEnviados;
use Tests\TestCase;

class RedefinirSenhaPorCodigoTest extends TestCase
{
    use CodigosEnviados, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->capturarCodigos();
    }

    private function redefinir(string $login, string $codigo, string $senha = 'nova-senha123')
    {
        return $this->postJson('/api/password/codigo/redefinir', [
            'login' => $login,
            'codigo' => $codigo,
            'password' => $senha,
            'password_confirmation' => $senha,
        ]);
    }

    public function test_redefine_com_codigo_por_email_e_encerra_os_tokens(): void
    {
        $user = User::factory()->create(['email' => 'ana@example.com', 'password' => bcrypt('senha-antiga')]);
        $user->createToken('celular-perdido');

        $this->postJson('/api/password/codigo', ['login' => 'ana@example.com', 'canal' => 'email'])
            ->assertOk()
            ->assertJsonPath('data.canal', 'email');

        $this->redefinir('ana@example.com', $this->codigoDoEmail('ana@example.com'))
            ->assertOk()
            ->assertJsonPath('message', 'Senha redefinida com sucesso.');

        $user->refresh();
        $this->assertTrue(Hash::check('nova-senha123', $user->password));
        $this->assertCount(0, $user->tokens);
        $this->assertDatabaseHas('registros_auditoria', ['acao' => 'conta.senha.redefinir', 'user_id' => $user->id]);
    }

    public function test_estudante_recebe_o_codigo_por_sms_no_celular_do_cadastro_e_entra_pelo_cpf(): void
    {
        $user = User::factory()->create(['cpf' => '52998224725', 'password' => bcrypt('senha-antiga')]);
        Estudante::factory()->create(['user_id' => $user->id, 'email' => $user->email, 'phone' => '12 99111-2222']);

        $this->postJson('/api/password/codigo', ['login' => '529.982.247-25', 'canal' => 'sms'])->assertOk();

        $this->redefinir('52998224725', $this->codigoDoSms('12991112222'))->assertOk();
        $this->assertTrue(Hash::check('nova-senha123', $user->fresh()->password));
        Mail::assertNothingQueued();
    }

    public function test_celular_confirmado_na_conta_tem_preferencia(): void
    {
        $user = User::factory()->create(['telefone' => '11987654321', 'telefone_verificado_em' => now()]);
        Estudante::factory()->create(['user_id' => $user->id, 'email' => $user->email, 'phone' => '12991112222']);

        $this->postJson('/api/password/codigo', ['login' => $user->email, 'canal' => 'sms'])->assertOk();

        $this->assertSame(['11987654321'], array_column($this->sms->enviados, 'celular'));
    }

    public function test_resposta_e_a_mesma_quando_nao_ha_conta_celular_ou_conta_ativa(): void
    {
        User::factory()->create(['email' => 'sem-celular@example.com']);
        User::factory()->create(['email' => 'inativo@example.com', 'ativo' => false]);

        $respostas = collect([
            ['login' => 'ninguem@example.com', 'canal' => 'email'],
            ['login' => 'ninguem@example.com', 'canal' => 'sms'],
            ['login' => 'sem-celular@example.com', 'canal' => 'sms'],
            ['login' => 'inativo@example.com', 'canal' => 'email'],
        ])->map(fn ($pedido) => $this->postJson('/api/password/codigo', $pedido)->assertOk()->json('message'));

        $this->assertSame(0, $this->totalDeCodigosEnviados());
        $this->assertSame($respostas[1], $respostas[2]);
        $this->assertSame($respostas[0], $respostas[3]);
    }

    public function test_codigo_errado_ou_de_outra_conta_nao_troca_a_senha(): void
    {
        $ana = User::factory()->create(['email' => 'ana@example.com', 'password' => bcrypt('senha-antiga')]);
        User::factory()->create(['email' => 'bia@example.com']);
        $this->postJson('/api/password/codigo', ['login' => 'ana@example.com', 'canal' => 'email']);
        $codigo = $this->codigoDoEmail('ana@example.com');

        $this->redefinir('bia@example.com', $codigo)->assertStatus(422)->assertJsonValidationErrors('codigo');
        $this->redefinir('ana@example.com', $codigo === '000000' ? '111111' : '000000')->assertStatus(422);

        $this->assertTrue(Hash::check('senha-antiga', $ana->fresh()->password));

        $this->redefinir('ana@example.com', $codigo)->assertOk();
        $this->redefinir('ana@example.com', $codigo, 'outra-senha123')->assertStatus(422);
    }

    public function test_codigo_enviado_ao_email_ou_celular_antigo_deixa_de_valer(): void
    {
        $user = User::factory()->create(['cpf' => '52998224725', 'email' => 'antigo@example.com']);
        $estudante = Estudante::factory()->create(['user_id' => $user->id, 'email' => 'antigo@example.com', 'phone' => '12991112222']);

        $this->postJson('/api/password/codigo', ['login' => '52998224725', 'canal' => 'email']);
        $porEmail = $this->codigoDoEmail('antigo@example.com');
        $estudante->update(['email' => 'novo@example.com']);
        $this->redefinir('52998224725', $porEmail)->assertStatus(422);

        $this->travel(61)->seconds();
        $this->postJson('/api/password/codigo', ['login' => '52998224725', 'canal' => 'sms']);
        $porSms = $this->codigoDoSms('12991112222');
        $estudante->update(['phone' => '12993334444']);
        $this->redefinir('52998224725', $porSms)->assertStatus(422);
    }

    public function test_senha_curta_ou_sem_confirmacao_e_recusada(): void
    {
        $this->postJson('/api/password/codigo/redefinir', [
            'login' => 'ana@example.com',
            'codigo' => '123456',
            'password' => 'curta',
            'password_confirmation' => 'outra',
        ])->assertStatus(422)->assertJsonValidationErrors('password');
    }

    public function test_canal_invalido_e_recusado(): void
    {
        $this->postJson('/api/password/codigo', ['login' => 'ana@example.com', 'canal' => 'whatsapp'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('canal');
    }

    public function test_redefinir_pelo_link_tambem_encerra_os_tokens(): void
    {
        $user = User::factory()->create(['email' => 'ana@example.com']);
        $user->createToken('antigo');

        $this->postJson('/api/password/reset', [
            'token' => app('auth.password.broker')->createToken($user),
            'email' => 'ana@example.com',
            'password' => 'nova-senha123',
            'password_confirmation' => 'nova-senha123',
        ])->assertOk();

        $this->assertCount(0, $user->fresh()->tokens);
    }
}
