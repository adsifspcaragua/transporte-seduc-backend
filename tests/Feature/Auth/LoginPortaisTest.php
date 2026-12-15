<?php

namespace Tests\Feature\Auth;

use App\Models\Estudante;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CodigosEnviados;
use Tests\TestCase;

class LoginPortaisTest extends TestCase
{
    use CodigosEnviados, RefreshDatabase;

    private const CPF = '529.982.247-25';

    protected function setUp(): void
    {
        parent::setUp();

        config(['sanctum.stateful' => ['localhost:5173']]);
        $this->withHeaders(['Origin' => 'http://localhost:5173']);
        $this->seed(RolePermissionSeeder::class);
    }

    private function conta(string $papel, array $atributos = []): User
    {
        $conta = User::factory()->create([
            'cpf' => self::CPF,
            'password' => 'senha-certa',
            ...$atributos,
        ]);
        $conta->roles()->attach(Role::where('title', $papel)->firstOrFail());

        return $conta;
    }

    private function login(string $portal, string $login, string $senha = 'senha-certa'): TestResponse
    {
        return $this->postJson('/api/login', [
            'portal' => $portal,
            'login' => $login,
            'password' => $senha,
        ]);
    }

    public static function equipe(): array
    {
        return [['gestor'], ['admin'], ['operador'], ['motorista']];
    }

    #[DataProvider('equipe')]
    public function test_equipe_entra_com_as_permissoes_do_papel(string $papel): void
    {
        $conta = $this->conta($papel);

        $this->login('administrativo', self::CPF)->assertOk()->assertJsonPath('user.id', $conta->id);
        $this->assertAuthenticatedAs($conta, 'web');
        $this->getJson('/api/me')->assertOk()->assertJsonPath('portal', 'administrativo');
        $this->getJson('/api/users')->assertStatus($papel === 'admin' ? 200 : 403);
        $this->getJson('/api/me/dispositivo')->assertForbidden();
    }

    public function test_estudante_entra_por_cpf_normalizado_e_so_consulta_o_proprio_portal(): void
    {
        $conta = $this->conta('estudante');
        Estudante::factory()->create(['user_id' => $conta->id]);

        $this->login('estudante', '52998224725')->assertOk();
        $this->assertAuthenticatedAs($conta, 'web');
        $this->getJson('/api/me')->assertOk()->assertJsonPath('portal', 'estudante');
        $this->getJson('/api/me/dispositivo')->assertOk();
        $this->getJson('/api/dashboard')->assertForbidden();
    }

    public function test_estudante_com_credenciais_validas_e_encaminhado_ao_portal_correto(): void
    {
        $conta = $this->conta('estudante');
        Estudante::factory()->create(['user_id' => $conta->id]);

        $this->login('administrativo', self::CPF)->assertForbidden()->assertJsonPath('portal', 'estudante');
        $this->assertGuest('web');
        $this->login('administrativo', self::CPF, 'errada')->assertUnauthorized()->assertJsonMissingPath('portal');
        $this->assertGuest('web');
    }

    public function test_gestor_e_conta_com_papeis_mistos_usam_o_portal_administrativo(): void
    {
        $conta = $this->conta('gestor');
        $this->login('estudante', self::CPF)->assertForbidden()->assertJsonPath('portal', 'administrativo');
        $this->assertGuest('web');

        $conta->roles()->attach(Role::where('title', 'estudante')->firstOrFail());
        Estudante::factory()->create(['user_id' => $conta->id]);
        $this->login('estudante', self::CPF)->assertForbidden()->assertJsonPath('portal', 'administrativo');
        $this->assertGuest('web');
        $this->login('administrativo', self::CPF)->assertOk();
        $this->getJson('/api/me/dispositivo')->assertForbidden();
    }

    public function test_estudante_precisa_de_cpf_vinculo_e_senha(): void
    {
        $conta = $this->conta('estudante');
        $this->login('estudante', self::CPF)->assertForbidden()->assertJsonPath('portal', null);
        $this->login('estudante', $conta->email)->assertUnprocessable()->assertJsonValidationErrors('login');

        Estudante::factory()->create(['user_id' => $conta->id]);
        $this->login('estudante', self::CPF, 'senha-incorreta')->assertUnauthorized()->assertJsonMissingPath('portal');
        $this->assertGuest('web');
    }

    public function test_cadastro_sem_conta_nao_autentica_nem_provisiona(): void
    {
        Estudante::factory()->create(['cpf' => self::CPF]);

        $this->login('estudante', self::CPF)->assertUnauthorized()->assertJsonMissingPath('portal');
        $this->assertGuest('web');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_conta_inativa_nao_abre_sessao(): void
    {
        $conta = $this->conta('gestor', ['ativo' => false]);

        $this->login('administrativo', $conta->cpf)->assertForbidden();
        $this->assertGuest('web');
    }

    public function test_login_administrativo_exige_cpf_e_preserva_email_no_contrato_legado(): void
    {
        $conta = $this->conta('gestor');
        $this->login('administrativo', $conta->email)->assertUnprocessable()->assertJsonValidationErrors('login');
        $this->assertGuest('web');

        $this->postJson('/api/login', ['login' => $conta->email, 'password' => 'senha-certa'])->assertOk();
        $this->assertAuthenticatedAs($conta, 'web');
    }

    public function test_mfa_do_portal_administrativo_mantem_o_contexto_e_abre_sessao(): void
    {
        $this->capturarCodigos();
        $conta = $this->conta('gestor', ['mfa_canal' => 'email']);
        $desafio = $this->login('administrativo', $conta->cpf)->assertAccepted()->json('data.desafio_id');
        $this->assertGuest('web');

        $this->postJson('/api/auth/mfa/reenviar', ['desafio_id' => $desafio])->assertAccepted();
        $this->postJson('/api/auth/mfa/verificar', [
            'desafio_id' => $desafio,
            'codigo' => $this->codigoDoEmail($conta->email),
        ])->assertOk();
        $this->assertAuthenticatedAs($conta, 'web');
    }

    public function test_mfa_do_estudante_revalida_o_vinculo_antes_de_abrir_sessao(): void
    {
        $this->capturarCodigos();
        $conta = $this->conta('estudante', ['mfa_canal' => 'email']);
        $cadastro = Estudante::factory()->create(['user_id' => $conta->id]);
        $desafio = $this->login('estudante', self::CPF)->assertAccepted()->json('data.desafio_id');

        $cadastro->update(['user_id' => null]);
        $this->postJson('/api/auth/mfa/verificar', [
            'desafio_id' => $desafio,
            'codigo' => $this->codigoDoEmail($conta->email),
        ])->assertForbidden();
        $this->assertGuest('web');
    }

    public static function portais(): array
    {
        return [['estudante', 'estudante'], ['gestor', 'administrativo']];
    }

    #[DataProvider('portais')]
    public function test_recuperacao_compartilhada_retorna_ao_portal_da_conta(string $papel, string $portal): void
    {
        Notification::fake();
        $conta = $this->conta($papel);
        if ($papel === 'estudante') {
            Estudante::factory()->create(['user_id' => $conta->id]);
        }

        $this->postJson('/api/password/email', ['email' => $conta->email])->assertOk();
        $aviso = Notification::sent($conta, ResetPassword::class)->sole();
        parse_str(parse_url($aviso->toMail($conta)->actionUrl, PHP_URL_QUERY), $query);
        $this->assertSame($portal, $query['portal']);
        $this->postJson('/api/password/reset', [
            'email' => $conta->email,
            'token' => $query['token'],
            'password' => 'senha-redefinida',
            'password_confirmation' => 'senha-redefinida',
        ])->assertOk();
        $this->login($portal, self::CPF, 'senha-redefinida')->assertOk();
    }
}
