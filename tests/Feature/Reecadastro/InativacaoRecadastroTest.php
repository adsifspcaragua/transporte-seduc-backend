<?php

namespace Tests\Feature\Reecadastro;

use App\Models\DocumentacaoReecadastro;
use App\Models\Estudante;
use App\Models\PeriodoReecadastro;
use App\Models\Role;
use App\Models\SolicitacaoReecadastro;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\AcessoPorCodigo;
use Tests\TestCase;

/**
 * Quem nao conclui o recadastro fica inativo ate concluir.
 *
 * Fechar o periodo inativa quem nao enviou (ou foi devolvido e nao corrigiu),
 * e o mesmo vale para quem deixou vencer o prazo extra do cronograma. O
 * inativado ainda envia o recadastro atrasado e volta a ativo quando a
 * responsavel aprova. Quem esta inativo por outro motivo continua de fora.
 */
class InativacaoRecadastroTest extends TestCase
{
    use AcessoPorCodigo, RefreshDatabase;

    private User $gestora;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->seed(RolePermissionSeeder::class);

        $this->gestora = User::factory()->create(['ativo' => true]);
        $this->gestora->roles()->sync(Role::where('title', 'admin')->pluck('id'));
    }

    /** Estudante que ja estava no transporte antes do periodo comecar. */
    private function veterano(array $atributos = []): Estudante
    {
        return Estudante::factory()->create(['created_at' => now()->subYear(), ...$atributos]);
    }

    private function solicitacao(Estudante $estudante, PeriodoReecadastro $periodo, string $status, array $atributos = []): SolicitacaoReecadastro
    {
        return SolicitacaoReecadastro::factory()->create([
            'estudante_id' => $estudante->id,
            'periodo_id' => $periodo->id,
            'status' => $status,
            ...$atributos,
        ]);
    }

    private function enviar(int $solicitacaoId, string $token, string $tipo)
    {
        return $this->postJson("/api/reecadastro/solicitacoes/{$solicitacaoId}/documentos", [
            'token' => $token,
            'type' => $tipo,
            'arquivo' => UploadedFile::fake()->create("{$tipo}.pdf", 120, 'application/pdf'),
        ]);
    }

    private function aprovar(SolicitacaoReecadastro $solicitacao)
    {
        Sanctum::actingAs($this->gestora);

        return $this->putJson("/api/reecadastro/solicitacoes/{$solicitacao->id}/analise", ['decisao' => 'Aprovado']);
    }

    public function test_fechar_o_periodo_inativa_quem_nao_concluiu_o_recadastro(): void
    {
        $periodo = PeriodoReecadastro::factory()->aberto()->create();
        $naoIniciou = $this->veterano();
        $naoEnviou = $this->veterano();
        $devolvido = $this->veterano();
        $emAnalise = $this->veterano();
        $aprovado = $this->veterano();
        $jaInativo = $this->veterano(['situacao' => 'Inativo']);
        // Entrou pela lista de espera depois que o periodo comecou.
        $novato = Estudante::factory()->create();
        $this->solicitacao($naoEnviou, $periodo, 'Pendente');
        $this->solicitacao($devolvido, $periodo, 'Pendencia');
        $this->solicitacao($emAnalise, $periodo, 'Em analise');
        $this->solicitacao($aprovado, $periodo, 'Aprovado');

        Sanctum::actingAs($this->gestora);
        $this->patchJson("/api/reecadastro/periodos/{$periodo->id}/fechar")
            ->assertOk()
            ->assertJsonPath('inativados', 3);

        foreach ([$naoIniciou, $naoEnviou, $devolvido] as $estudante) {
            $estudante->refresh();
            $this->assertSame('Inativo', $estudante->situacao);
            $this->assertSame($periodo->id, $estudante->recadastro_pendente_id);
        }

        foreach ([$emAnalise, $aprovado, $novato] as $estudante) {
            $estudante->refresh();
            $this->assertSame('Ativo', $estudante->situacao);
            $this->assertNull($estudante->recadastro_pendente_id);
        }

        $this->assertNull($jaInativo->refresh()->recadastro_pendente_id);
    }

    public function test_fechar_um_periodo_ja_fechado_nao_inativa_ninguem(): void
    {
        $periodo = PeriodoReecadastro::factory()->create();
        $estudante = $this->veterano();

        Sanctum::actingAs($this->gestora);
        $this->patchJson("/api/reecadastro/periodos/{$periodo->id}/fechar")
            ->assertOk()
            ->assertJsonPath('inativados', 0);

        $this->assertSame('Ativo', $estudante->refresh()->situacao);
    }

    public function test_abrir_outro_periodo_fecha_o_anterior_e_inativa_quem_nao_concluiu(): void
    {
        $anterior = PeriodoReecadastro::factory()->aberto()->create();
        $novo = PeriodoReecadastro::factory()->create();
        $estudante = $this->veterano();

        Sanctum::actingAs($this->gestora);
        $this->patchJson("/api/reecadastro/periodos/{$novo->id}/abrir")
            ->assertOk()
            ->assertJsonPath('inativados', 1);

        $this->assertSame('Fechado', $anterior->refresh()->status);
        $this->assertSame('Inativo', $estudante->refresh()->situacao);
        $this->assertSame($anterior->id, $estudante->recadastro_pendente_id);
    }

    public function test_quem_deve_o_recadastro_envia_atrasado_e_volta_a_ativo_quando_aprovado(): void
    {
        $periodo = PeriodoReecadastro::factory()->create();
        $estudante = $this->veterano(['situacao' => 'Inativo', 'recadastro_pendente_id' => $periodo->id]);

        $this->postJson('/api/reecadastro/consulta', ['cpf' => $estudante->cpf])->assertOk();
        $acesso = $this->acessarComCodigo('/api/reecadastro/consulta', $estudante->cpf)
            ->assertOk()
            ->assertJsonPath('data.atrasado', true)
            ->assertJsonPath('data.pode_enviar', true)
            ->assertJsonPath('data.periodo.id', $periodo->id)
            ->json('data');

        foreach (array_keys(DocumentacaoReecadastro::TIPOS) as $tipo) {
            $this->enviar($acesso['solicitacao_id'], $acesso['token'], $tipo)->assertOk();
        }

        $this->postJson("/api/reecadastro/solicitacoes/{$acesso['solicitacao_id']}/finalizar", [
            'token' => $acesso['token'],
            'possui_matricula' => true,
            'possui_cronograma' => true,
            'aceite_veracidade' => true,
            'aceite_ciencia' => true,
        ])->assertOk()
            ->assertJsonPath('data.status', 'Em analise')
            ->assertJsonPath('message', 'Recadastro enviado. Seus dados estão em análise. O transporte volta quando a responsável aprovar.');

        // Enviar nao reativa: quem decide e a responsavel.
        $this->assertSame('Inativo', $estudante->refresh()->situacao);

        $this->aprovar(SolicitacaoReecadastro::find($acesso['solicitacao_id']))->assertOk();

        $estudante->refresh();
        $this->assertSame('Ativo', $estudante->situacao);
        $this->assertNull($estudante->recadastro_pendente_id);
    }

    public function test_area_do_aluno_deixa_entrar_quem_deve_o_recadastro(): void
    {
        $periodo = PeriodoReecadastro::factory()->create();
        $estudante = $this->veterano(['situacao' => 'Inativo', 'recadastro_pendente_id' => $periodo->id]);

        $this->acessarComCodigo('/api/area-estudante/acesso', $estudante->cpf)
            ->assertOk()
            ->assertJsonPath('fluxo', 'recadastro')
            ->assertJsonPath('data.atrasado', true)
            ->assertJsonPath('data.pode_enviar', true);
    }

    public function test_inativo_por_outro_motivo_continua_sem_entrar(): void
    {
        PeriodoReecadastro::factory()->aberto()->create();
        $estudante = $this->veterano(['situacao' => 'Inativo']);

        $this->acessarComCodigo('/api/reecadastro/consulta', $estudante->cpf)
            ->assertForbidden();
        $this->acessarComCodigo('/api/area-estudante/acesso', $estudante->cpf)
            ->assertForbidden();
    }

    public function test_com_o_periodo_fechado_quem_esta_em_dia_nao_envia_nada(): void
    {
        $periodo = PeriodoReecadastro::factory()->create();
        $estudante = $this->veterano();
        $this->solicitacao($estudante, $periodo, 'Pendente', ['access_token' => 'token-de-teste', 'token_expira_em' => now()->addHour()]);

        $this->postJson('/api/reecadastro/consulta', ['cpf' => $estudante->cpf])->assertStatus(409);
        $this->enviar(SolicitacaoReecadastro::first()->id, 'token-de-teste', 'comprovante_residencia')
            ->assertStatus(409);
    }

    public function test_ativar_na_ficha_encerra_a_pendencia(): void
    {
        $periodo = PeriodoReecadastro::factory()->create();
        $estudante = $this->veterano(['situacao' => 'Inativo', 'recadastro_pendente_id' => $periodo->id]);

        Sanctum::actingAs($this->gestora);
        $this->getJson("/api/estudantes/{$estudante->id}")
            ->assertOk()
            ->assertJsonPath('data.recadastro_pendente.referencia', $periodo->referencia);

        $this->putJson("/api/estudantes/{$estudante->id}", ['situacao' => 'Ativo'])->assertOk();

        $this->assertNull($estudante->refresh()->recadastro_pendente_id);
    }

    public function test_cronograma_vencido_inativa_uma_vez_so(): void
    {
        $vencido = PeriodoReecadastro::factory()->create([
            'data_inicio' => now()->subDays(40)->toDateString(),
            'data_fim' => now()->subDays(10)->toDateString(),
            'cronograma_ate' => now()->subDays(5)->toDateString(),
        ]);
        $correndo = PeriodoReecadastro::factory()->create([
            'data_inicio' => now()->subDays(31)->toDateString(),
            'data_fim' => now()->subDay()->toDateString(),
            'cronograma_ate' => now()->addDays(9)->toDateString(),
        ]);
        $semCronograma = $this->solicitacao($this->veterano(), $vencido, 'Aprovado', ['prazo_cronograma' => true]);
        $entregou = $this->solicitacao($this->veterano(), $vencido, 'Aprovado', ['prazo_cronograma' => true]);
        DocumentacaoReecadastro::create([
            'solicitacao_id' => $entregou->id,
            'estudante_id' => $entregou->estudante_id,
            'type' => 'cronograma_aulas',
            'file_path' => 'reecadastro/cronograma_aulas.pdf',
            'nome_original' => 'cronograma.pdf',
            'status' => 'Enviado',
        ]);
        $aindaNoPrazo = $this->solicitacao($this->veterano(), $correndo, 'Em analise', ['prazo_cronograma' => true]);

        $this->artisan('recadastro:cronograma-vencido')->assertExitCode(0);

        $estudante = $semCronograma->estudante->refresh();
        $this->assertSame('Inativo', $estudante->situacao);
        $this->assertSame($vencido->id, $estudante->recadastro_pendente_id);
        $this->assertNotNull($semCronograma->refresh()->cronograma_vencido_em);
        $this->assertSame('Ativo', $entregou->estudante->refresh()->situacao);
        $this->assertSame('Ativo', $aindaNoPrazo->estudante->refresh()->situacao);

        // A responsavel reativou a mao: a tarefa do dia seguinte nao derruba de novo.
        $estudante->update(['situacao' => 'Ativo', 'recadastro_pendente_id' => null]);
        $this->artisan('recadastro:cronograma-vencido')->assertExitCode(0);
        $this->assertSame('Ativo', $estudante->refresh()->situacao);
    }

    public function test_cronograma_atrasado_volta_para_a_fila_e_aprovar_reativa(): void
    {
        $periodo = PeriodoReecadastro::factory()->create([
            'data_inicio' => now()->subDays(40)->toDateString(),
            'data_fim' => now()->subDays(10)->toDateString(),
        ]);
        $estudante = $this->veterano(['situacao' => 'Inativo', 'recadastro_pendente_id' => $periodo->id]);
        $solicitacao = $this->solicitacao($estudante, $periodo, 'Aprovado', [
            'prazo_cronograma' => true,
            'cronograma_vencido_em' => now(),
            'access_token' => 'token-de-teste',
            'token_expira_em' => now()->addHour(),
        ]);

        // So o cronograma: o resto do recadastro ja foi aprovado.
        $this->enviar($solicitacao->id, 'token-de-teste', 'comprovante_residencia')->assertStatus(409);
        $this->enviar($solicitacao->id, 'token-de-teste', 'cronograma_aulas')->assertOk();
        $this->assertSame('Em analise', $solicitacao->refresh()->status);

        $this->aprovar($solicitacao)->assertOk();

        $this->assertSame('Ativo', $estudante->refresh()->situacao);
        $this->assertNull($estudante->recadastro_pendente_id);
    }

    public function test_lista_de_quem_nao_recadastrou_deixa_de_fora_quem_entrou_depois(): void
    {
        $periodo = PeriodoReecadastro::factory()->aberto()->create();
        $veterano = $this->veterano();
        Estudante::factory()->create();

        Sanctum::actingAs($this->gestora);
        $this->getJson("/api/reecadastro/periodos/{$periodo->id}/ausentes")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $veterano->id);
    }
}
