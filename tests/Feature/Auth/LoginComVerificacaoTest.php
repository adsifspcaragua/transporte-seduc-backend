<?php

namespace Tests\Feature\Auth;

use App\Models\CodigoVerificacao;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\Support\CodigosEnviados;
use Tests\TestCase;

class LoginComVerificacaoTest extends TestCase
{
    use CodigosEnviados, RefreshDatabase;

    private const FRONTEND_ORIGIN = 'http://localhost:5173';

    protected function setUp(): void
    {
        parent::setUp();

        $this->capturarCodigos();
    }

    private function conta(array $atributos = []): User
    {
        return User::factory()->create([
            'email' => 'maria@example.com',
            'password' => bcrypt('senha-certa'),
            ...$atributos,
        ]);
    }

    private function pedirToken(string $login = 'maria@example.com'): TestResponse
    {
        return $this->postJson('/api/auth/token', [
            'login' => $login,
            'password' => 'senha-certa',
            'device_name' => 'celular',
        ]);
    }

    public function test_conta_sem_verificacao_continua_entrando_so_com_a_senha(): void
    {
        $this->conta();

        $this->pedirToken()->assertOk()->assertJsonStructure(['access_token']);
        $this->assertSame(0, $this->totalDeCodigosEnviados());
    }

    public function test_com_verificacao_por_email_a_senha_so_entrega_um_desafio(): void
    {
        $user = $this->conta(['mfa_canal' => 'email']);

        $desafio = $this->pedirToken()
            ->assertStatus(202)
            ->assertJsonPath('mfa_requerido', true)
            ->assertJsonPath('data.canal', 'email')
            ->assertJsonPath('data.destino_mascarado', 'ma***@e***.com')
            ->assertJsonMissingPath('access_token')
            ->json('data.desafio_id');

        $resposta = $this->postJson('/api/auth/mfa/verificar', [
            'desafio_id' => $desafio,
            'codigo' => $this->codigoDoEmail($user->email),
        ])->assertOk()->assertJsonPath('user.id', $user->id);

        $this->assertSame('celular', $user->tokens()->sole()->name);
        $this->withToken($resposta->json('access_token'))->getJson('/api/me')->assertOk();
    }

    public function test_com_verificacao_por_sms_o_codigo_vai_para_o_celular_confirmado(): void
    {
        $user = $this->conta([
            'mfa_canal' => 'sms',
            'telefone' => '12991234567',
            'telefone_verificado_em' => now(),
        ]);

        $desafio = $this->pedirToken('maria@example.com')
            ->assertStatus(202)
            ->assertJsonPath('data.canal', 'sms')
            ->assertJsonPath('data.destino_mascarado', '(12) 9****-4567')
            ->json('data.desafio_id');

        $this->postJson('/api/auth/mfa/verificar', [
            'desafio_id' => $desafio,
            'codigo' => $this->codigoDoSms('12991234567'),
        ])->assertOk();

        Mail::assertNothingQueued();
        $this->assertCount(1, $user->tokens);
    }

    public function test_sms_sem_celular_confirmado_manda_o_codigo_por_email(): void
    {
        $this->conta(['mfa_canal' => 'sms', 'telefone' => '12991234567']);

        $this->pedirToken()->assertStatus(202)->assertJsonPath('data.canal', 'email');
        $this->assertSame([], $this->sms->enviados);
    }

    public function test_login_por_cpf_tambem_pede_o_codigo(): void
    {
        $this->conta(['mfa_canal' => 'email', 'cpf' => '529.982.247-25']);

        $this->pedirToken('52998224725')->assertStatus(202);
    }

    public function test_codigo_errado_gasta_tentativas_ate_bloquear_o_desafio(): void
    {
        $user = $this->conta(['mfa_canal' => 'email']);
        $desafio = $this->pedirToken()->json('data.desafio_id');
        $codigo = $this->codigoDoEmail($user->email);
        $errado = $codigo === '000000' ? '111111' : '000000';

        foreach (range(1, 5) as $_) {
            $this->postJson('/api/auth/mfa/verificar', ['desafio_id' => $desafio, 'codigo' => $errado])
                ->assertStatus(422)
                ->assertJsonValidationErrors('codigo');
        }

        $this->postJson('/api/auth/mfa/verificar', ['desafio_id' => $desafio, 'codigo' => $codigo])->assertStatus(422);
        $this->assertCount(0, $user->tokens);
    }

    public function test_o_codigo_vale_uma_vez_e_expira(): void
    {
        $user = $this->conta(['mfa_canal' => 'email']);
        $desafio = $this->pedirToken()->json('data.desafio_id');
        $codigo = $this->codigoDoEmail($user->email);

        $this->postJson('/api/auth/mfa/verificar', ['desafio_id' => $desafio, 'codigo' => $codigo])->assertOk();
        $this->postJson('/api/auth/mfa/verificar', ['desafio_id' => $desafio, 'codigo' => $codigo])->assertStatus(422);

        $this->travel(2)->minutes();
        $desafio = $this->pedirToken()->json('data.desafio_id');
        $codigo = $this->codigoDoEmail($user->email);
        $this->travel(11)->minutes();

        $this->postJson('/api/auth/mfa/verificar', ['desafio_id' => $desafio, 'codigo' => $codigo])->assertStatus(422);
    }

    public function test_reenvio_em_menos_de_um_minuto_nao_manda_outro_codigo(): void
    {
        $user = $this->conta(['mfa_canal' => 'email']);
        $desafio = $this->pedirToken()->json('data.desafio_id');

        $this->postJson('/api/auth/mfa/reenviar', ['desafio_id' => $desafio])
            ->assertStatus(202)
            ->assertJsonPath('data.desafio_id', $desafio);
        $this->assertSame(1, $this->totalDeCodigosEnviados());

        $this->travel(61)->seconds();
        $antigo = $this->codigoDoEmail($user->email);
        $novo = $this->postJson('/api/auth/mfa/reenviar', ['desafio_id' => $desafio])
            ->assertStatus(202)
            ->json('data.desafio_id');

        $this->assertNotSame($desafio, $novo);
        $this->assertSame(2, $this->totalDeCodigosEnviados());
        // O codigo antigo deixou de valer.
        $this->postJson('/api/auth/mfa/verificar', ['desafio_id' => $desafio, 'codigo' => $antigo])->assertStatus(422);
        $this->postJson('/api/auth/mfa/verificar', ['desafio_id' => $novo, 'codigo' => $this->codigoDoEmail($user->email)])->assertOk();
    }

    public function test_limite_de_codigos_por_hora(): void
    {
        $this->conta(['mfa_canal' => 'email']);

        foreach (range(1, 5) as $_) {
            $this->pedirToken()->assertStatus(202);
            $this->travel(61)->seconds();
        }

        $this->pedirToken()->assertStatus(429);
        $this->assertSame(5, $this->totalDeCodigosEnviados());
    }

    public function test_troca_de_senha_invalida_o_reenvio_de_desafio_anterior(): void
    {
        $user = $this->conta(['mfa_canal' => 'email']);
        $desafio = $this->pedirToken()->assertStatus(202)->json('data.desafio_id');

        $this->actingAs($user)->putJson('/api/me/password', [
            'current_password' => 'senha-certa',
            'password' => 'uma nova senha',
            'password_confirmation' => 'uma nova senha',
        ])->assertOk();

        $this->postJson('/api/auth/mfa/reenviar', ['desafio_id' => $desafio])->assertUnprocessable();
        $this->assertSame(1, $this->totalDeCodigosEnviados());
    }

    public function test_conta_inativada_depois_da_senha_nao_entra_com_o_codigo(): void
    {
        $user = $this->conta(['mfa_canal' => 'email']);
        $desafio = $this->pedirToken()->json('data.desafio_id');
        $user->update(['ativo' => false]);

        $this->postJson('/api/auth/mfa/verificar', [
            'desafio_id' => $desafio,
            'codigo' => $this->codigoDoEmail($user->email),
        ])->assertForbidden();
    }

    public function test_desafio_desconhecido_e_recusado(): void
    {
        $this->postJson('/api/auth/mfa/verificar', [
            'desafio_id' => '9b1f6c1e-2f3a-4c5d-8e9f-0a1b2c3d4e5f',
            'codigo' => '123456',
        ])->assertStatus(422);

        $this->postJson('/api/auth/mfa/reenviar', [
            'desafio_id' => '9b1f6c1e-2f3a-4c5d-8e9f-0a1b2c3d4e5f',
        ])->assertStatus(422);
    }

    public function test_codigo_de_outra_finalidade_nao_conclui_o_login(): void
    {
        $user = $this->conta(['mfa_canal' => 'email']);
        $this->postJson('/api/password/codigo', ['login' => $user->email, 'canal' => 'email'])->assertOk();
        $redefinir = CodigoVerificacao::where('finalidade', CodigoVerificacao::REDEFINIR_SENHA)->sole();

        $this->postJson('/api/auth/mfa/verificar', [
            'desafio_id' => $redefinir->public_id,
            'codigo' => $this->codigoDoEmail($user->email),
        ])->assertStatus(422);
    }

    public function test_login_por_sessao_conclui_a_sessao_so_depois_do_codigo(): void
    {
        config([
            'session.driver' => 'database',
            'session.connection' => config('database.default'),
            'session.table' => 'sessions',
        ]);
        $user = $this->conta(['mfa_canal' => 'email']);

        $csrf = $this->withHeaders($this->statefulHeaders())->get('/sanctum/csrf-cookie');
        $cookies = $this->extractCookies($csrf);
        $sessao = $cookies[config('session.cookie')];

        $login = $this
            ->withCredentials()
            ->withHeaders($this->statefulHeaders($cookies['XSRF-TOKEN']))
            ->withUnencryptedCookies(['XSRF-TOKEN' => $cookies['XSRF-TOKEN'], config('session.cookie') => $sessao])
            ->postJson('/api/login', ['login' => $user->email, 'password' => 'senha-certa'])
            ->assertStatus(202);
        $sessao = $this->cookieValue($login, config('session.cookie'), $sessao);

        // So a senha nao abre a sessao.
        $this->app['auth']->forgetGuards();
        $this->withCredentials()
            ->withHeaders($this->statefulHeaders())
            ->withUnencryptedCookies([config('session.cookie') => $sessao])
            ->getJson('/api/me')
            ->assertUnauthorized();

        $verificado = $this
            ->withCredentials()
            ->withHeaders($this->statefulHeaders($cookies['XSRF-TOKEN']))
            ->withUnencryptedCookies(['XSRF-TOKEN' => $cookies['XSRF-TOKEN'], config('session.cookie') => $sessao])
            ->postJson('/api/auth/mfa/verificar', [
                'desafio_id' => $login->json('data.desafio_id'),
                'codigo' => $this->codigoDoEmail($user->email),
            ])
            ->assertOk()
            ->assertJsonMissingPath('access_token')
            ->assertJsonPath('user.id', $user->id);
        $sessao = $this->cookieValue($verificado, config('session.cookie'), $sessao);

        $this->app['auth']->forgetGuards();
        $this->withCredentials()
            ->withHeaders($this->statefulHeaders())
            ->withUnencryptedCookies([config('session.cookie') => $sessao])
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('id', $user->id);
    }

    /**
     * @return array<string, string>
     */
    private function extractCookies(TestResponse $response): array
    {
        return collect($response->headers->getCookies())
            ->mapWithKeys(fn (Cookie $cookie) => [$cookie->getName() => urldecode($cookie->getValue())])
            ->all();
    }

    private function cookieValue(TestResponse $response, string $name, string $default): string
    {
        return $this->extractCookies($response)[$name] ?? $default;
    }

    /**
     * @return array<string, string>
     */
    private function statefulHeaders(?string $xsrfToken = null): array
    {
        return array_filter([
            'Origin' => self::FRONTEND_ORIGIN,
            'Referer' => self::FRONTEND_ORIGIN.'/login',
            'Accept' => 'application/json',
            'X-XSRF-TOKEN' => $xsrfToken,
        ]);
    }
}
