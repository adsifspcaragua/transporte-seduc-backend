<?php

namespace Tests\Feature\Auth;

use App\Models\Estudante;
use App\Models\RegistroAuditoria;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CodigosEnviados;
use Tests\TestCase;

class GerenciarVerificacaoTest extends TestCase
{
    use CodigosEnviados, RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->capturarCodigos();
        $this->user = User::factory()->create([
            'email' => 'joao@example.com',
            'password' => bcrypt('senha-certa'),
        ]);
    }

    public function test_estado_inicial_desligada(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson('/api/me/mfa')
            ->assertOk()
            ->assertJsonPath('data.mfa_ativa', false)
            ->assertJsonPath('data.canal', null)
            ->assertJsonPath('data.email_mascarado', 'jo***@e***.com')
            ->assertJsonPath('data.celular_mascarado', null);
    }

    public function test_ativar_por_email_pede_senha_e_codigo(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/me/mfa', ['canal' => 'email', 'password' => 'errada'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');
        Mail::assertNothingQueued();

        $this->postJson('/api/me/mfa', ['canal' => 'email', 'password' => 'senha-certa'])
            ->assertStatus(202)
            ->assertJsonPath('data.destino_mascarado', 'jo***@e***.com');

        // Ainda nao liga sem o codigo.
        $this->assertNull($this->user->fresh()->mfa_canal);

        $this->postJson('/api/me/mfa/confirmar', ['codigo' => $this->codigoDoEmail('joao@example.com')])
            ->assertOk()
            ->assertJsonPath('data.mfa_ativa', true)
            ->assertJsonPath('data.canal', 'email');

        $this->assertSame('email', $this->user->fresh()->mfa_canal);
        $this->assertDatabaseHas('registros_auditoria', ['acao' => 'conta.mfa.ativar', 'user_id' => $this->user->id]);
    }

    public function test_ativar_por_sms_confirma_o_celular_informado(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/me/mfa', ['canal' => 'sms', 'telefone' => '1234', 'password' => 'senha-certa'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('telefone');

        $this->postJson('/api/me/mfa', ['canal' => 'sms', 'telefone' => '(12) 99876-5432', 'password' => 'senha-certa'])
            ->assertStatus(202)
            ->assertJsonPath('data.destino_mascarado', '(12) 9****-5432');

        $this->postJson('/api/me/mfa/confirmar', ['codigo' => $this->codigoDoSms('12998765432')])
            ->assertOk()
            ->assertJsonPath('data.canal', 'sms')
            ->assertJsonPath('data.celular_confirmado', true);

        $user = $this->user->fresh();
        $this->assertSame('12998765432', $user->telefone);
        $this->assertNotNull($user->telefone_verificado_em);
    }

    public function test_estudante_ativa_sms_com_o_celular_do_cadastro(): void
    {
        Estudante::factory()->create(['user_id' => $this->user->id, 'email' => 'joao@example.com', 'phone' => '(12) 98111-2233']);
        Sanctum::actingAs($this->user);

        $this->getJson('/api/me/mfa')->assertJsonPath('data.celular_mascarado', '(12) 9****-2233');

        $this->postJson('/api/me/mfa', ['canal' => 'sms', 'password' => 'senha-certa'])->assertStatus(202);
        $this->postJson('/api/me/mfa/confirmar', ['codigo' => $this->codigoDoSms('12981112233')])->assertOk();

        $this->assertSame('12981112233', $this->user->fresh()->telefone);
    }

    public function test_sms_sem_celular_conhecido_pede_o_numero(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson('/api/me/mfa', ['canal' => 'sms', 'password' => 'senha-certa'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('telefone');
    }

    public function test_codigo_de_ativacao_errado_nao_liga(): void
    {
        Sanctum::actingAs($this->user);
        $this->postJson('/api/me/mfa', ['canal' => 'email', 'password' => 'senha-certa'])->assertStatus(202);
        $errado = $this->codigoDoEmail('joao@example.com') === '000000' ? '111111' : '000000';

        $this->postJson('/api/me/mfa/confirmar', ['codigo' => $errado])
            ->assertStatus(422)
            ->assertJsonValidationErrors('codigo');
        $this->assertNull($this->user->fresh()->mfa_canal);
    }

    public function test_depois_de_ativar_o_login_pede_o_codigo(): void
    {
        Sanctum::actingAs($this->user);
        $this->postJson('/api/me/mfa', ['canal' => 'email', 'password' => 'senha-certa']);
        $this->postJson('/api/me/mfa/confirmar', ['codigo' => $this->codigoDoEmail('joao@example.com')])->assertOk();
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/auth/token', ['login' => 'joao@example.com', 'password' => 'senha-certa'])
            ->assertStatus(202)
            ->assertJsonPath('mfa_requerido', true);
    }

    public function test_desativar_pede_a_senha(): void
    {
        $this->user->forceFill(['mfa_canal' => 'email'])->save();
        Sanctum::actingAs($this->user);

        $this->deleteJson('/api/me/mfa', ['password' => 'errada'])->assertStatus(422);
        $this->assertSame('email', $this->user->fresh()->mfa_canal);

        $this->deleteJson('/api/me/mfa', ['password' => 'senha-certa'])
            ->assertOk()
            ->assertJsonPath('data.mfa_ativa', false);
        $this->assertNull($this->user->fresh()->mfa_canal);
        $this->assertDatabaseHas('registros_auditoria', ['acao' => 'conta.mfa.desativar']);
    }

    public function test_gestao_desativa_com_motivo_para_quem_perdeu_o_celular(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $this->user->forceFill(['mfa_canal' => 'sms', 'telefone' => '12998765432', 'telefone_verificado_em' => now()])->save();
        $gestor = User::factory()->create();
        $gestor->roles()->sync(Role::where('title', 'admin')->pluck('id'));
        $semPermissao = User::factory()->create();

        Sanctum::actingAs($semPermissao);
        $this->patchJson("/api/users/{$this->user->id}/mfa/desativar", ['motivo' => 'Perdeu o celular'])->assertForbidden();

        Sanctum::actingAs($gestor);
        $this->patchJson("/api/users/{$this->user->id}/mfa/desativar", [])->assertStatus(422);
        $this->patchJson("/api/users/{$this->user->id}/mfa/desativar", ['motivo' => 'Perdeu o celular'])
            ->assertOk()
            ->assertJsonPath('data.mfa_ativa', false);
        $this->patchJson("/api/users/{$this->user->id}/mfa/desativar", ['motivo' => 'Perdeu o celular'])->assertStatus(409);

        $this->assertNull($this->user->fresh()->mfa_canal);
        $registro = RegistroAuditoria::where('acao', 'conta.mfa.desativar_gestao')->sole();
        $this->assertSame($gestor->id, $registro->user_id);
        $this->assertSame('Perdeu o celular', $registro->justificativa);
    }
}
