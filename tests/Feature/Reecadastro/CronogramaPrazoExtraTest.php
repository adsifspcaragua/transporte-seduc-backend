<?php

namespace Tests\Feature\Reecadastro;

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
 * O cronograma de aulas e opcional no recadastro. Quem nao o tem ainda pede o
 * prazo e pode manda-lo depois, ate o fim do recadastro mais os dias que a
 * responsavel define no periodo.
 *
 * O prazo extra vale so para o cronograma e so para quem pediu: quem ja
 * entregou tudo, ou quer mandar outro documento, segue o recadastro — senao
 * ninguem entregaria dentro do prazo.
 */
class CronogramaPrazoExtraTest extends TestCase
{
    use AcessoPorCodigo, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    private function arquivo(string $nome = 'cronograma.pdf'): UploadedFile
    {
        return UploadedFile::fake()->create($nome, 120, 'application/pdf');
    }

    /** Periodo ja fechado que terminou ha `$diasAtras` dias. */
    private function periodoEncerrado(int $diasAtras, int $prazoCronograma): PeriodoReecadastro
    {
        return PeriodoReecadastro::factory()->create([
            'data_inicio' => now()->subDays($diasAtras + 30)->toDateString(),
            'data_fim' => now()->subDays($diasAtras)->toDateString(),
            'cronograma_ate' => now()->subDays($diasAtras)->addDays($prazoCronograma)->toDateString(),
        ]);
    }

    private function enviadaSemCronograma(PeriodoReecadastro $periodo, array $atributos = []): SolicitacaoReecadastro
    {
        return SolicitacaoReecadastro::factory()->emAnalise()->comToken()->create([
            'periodo_id' => $periodo->id,
            'prazo_cronograma' => true,
            ...$atributos,
        ]);
    }

    private function enviarDocumento(SolicitacaoReecadastro $solicitacao, string $tipo = 'cronograma_aulas')
    {
        return $this->postJson("/api/reecadastro/solicitacoes/{$solicitacao->id}/documentos", [
            'token' => 'token-de-teste',
            'type' => $tipo,
            'arquivo' => $this->arquivo("{$tipo}.pdf"),
        ]);
    }

    public function test_recadastro_sem_o_cronograma_vai_para_analise_e_informa_o_prazo(): void
    {
        $periodo = PeriodoReecadastro::factory()->aberto()->create(['cronograma_ate' => now()->addDays(35)->toDateString()]);
        $estudante = Estudante::factory()->create();
        $acesso = $this->acessarComCodigo('/api/reecadastro/consulta', $estudante->cpf)->assertOk()->json('data');

        foreach (['declaracao_matricula', 'comprovante_residencia'] as $tipo) {
            $this->postJson("/api/reecadastro/solicitacoes/{$acesso['solicitacao_id']}/documentos", [
                'token' => $acesso['token'],
                'type' => $tipo,
                'arquivo' => $this->arquivo("{$tipo}.pdf"),
            ])->assertOk();
        }

        $prazo = $periodo->data_fim->copy()->addDays(10);

        $this->postJson("/api/reecadastro/solicitacoes/{$acesso['solicitacao_id']}/finalizar", [
            'token' => $acesso['token'],
            'possui_matricula' => true,
            'possui_cronograma' => false,
            'prazo_cronograma' => true,
            'aceite_veracidade' => true,
            'aceite_ciencia' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'Em analise')
            ->assertJsonPath('data.cronograma.aguarda', true)
            ->assertJsonPath('data.cronograma.prazo_ate', $prazo->toDateString())
            ->assertJsonPath('data.cronograma.pode_enviar', true)
            ->assertJson([
                'message' => 'Recadastro enviado. Seus dados estão em análise. Envie o cronograma de aulas até '.$prazo->format('d/m/Y').'.',
            ]);
    }

    public function test_cronograma_entra_depois_do_periodo_fechado_dentro_do_prazo_extra(): void
    {
        $solicitacao = $this->enviadaSemCronograma($this->periodoEncerrado(diasAtras: 3, prazoCronograma: 10));

        $this->enviarDocumento($solicitacao)
            ->assertOk()
            ->assertJsonPath('data.cronograma.aguarda', false)
            ->assertJsonPath('data.cronograma.pode_enviar', false);

        $this->assertDatabaseHas('documentacoes_reecadastro', [
            'solicitacao_id' => $solicitacao->id,
            'type' => 'cronograma_aulas',
            'status' => 'Enviado',
        ]);
        // O recadastro continua onde estava: so o documento chegou.
        $this->assertSame('Em analise', $solicitacao->refresh()->status);
    }

    public function test_cronograma_de_recadastro_ja_aprovado_tambem_entra_no_prazo_extra(): void
    {
        $solicitacao = $this->enviadaSemCronograma(
            $this->periodoEncerrado(diasAtras: 1, prazoCronograma: 5),
            ['status' => 'Aprovado'],
        );

        $this->enviarDocumento($solicitacao)->assertOk();
    }

    public function test_prazo_extra_nao_vale_para_os_outros_documentos(): void
    {
        $solicitacao = $this->enviadaSemCronograma($this->periodoEncerrado(diasAtras: 3, prazoCronograma: 10));

        $this->enviarDocumento($solicitacao, 'comprovante_residencia')->assertStatus(409);
    }

    public function test_cronograma_depois_do_prazo_extra_e_recusado(): void
    {
        $solicitacao = $this->enviadaSemCronograma($this->periodoEncerrado(diasAtras: 11, prazoCronograma: 10));

        $this->enviarDocumento($solicitacao)->assertStatus(409);
    }

    public function test_quem_nao_pediu_o_prazo_nao_ganha_o_prazo_extra(): void
    {
        $solicitacao = $this->enviadaSemCronograma(
            $this->periodoEncerrado(diasAtras: 3, prazoCronograma: 10),
            ['prazo_cronograma' => false],
        );

        $this->enviarDocumento($solicitacao)->assertStatus(409);
    }

    public function test_recadastro_rejeitado_nao_recebe_o_cronograma(): void
    {
        $solicitacao = $this->enviadaSemCronograma(
            $this->periodoEncerrado(diasAtras: 1, prazoCronograma: 10),
            ['status' => 'Rejeitado'],
        );

        $this->enviarDocumento($solicitacao)->assertStatus(409);
    }

    public function test_area_do_aluno_com_periodo_fechado_so_abre_para_quem_ainda_pode_mandar_o_cronograma(): void
    {
        $periodo = $this->periodoEncerrado(diasAtras: 2, prazoCronograma: 7);
        $comPrazo = Estudante::factory()->create();
        $semPrazo = Estudante::factory()->create();
        $this->enviadaSemCronograma($periodo, ['estudante_id' => $comPrazo->id]);
        $this->enviadaSemCronograma($periodo, ['estudante_id' => $semPrazo->id, 'prazo_cronograma' => false]);

        $this->acessarComCodigo('/api/area-estudante/acesso', $comPrazo->cpf)
            ->assertOk()
            ->assertJsonPath('fluxo', 'recadastro')
            ->assertJsonPath('data.pode_enviar', false)
            ->assertJsonPath('data.cronograma.pode_enviar', true);

        $this->acessarComCodigo('/api/area-estudante/acesso', $semPrazo->cpf)
            ->assertStatus(409)
            ->assertJson(['message' => 'O período de recadastro está fechado no momento.']);
    }

    public function test_responsavel_define_a_data_do_prazo_extra_no_periodo(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $gestor = User::factory()->create(['ativo' => true]);
        $gestor->roles()->sync(Role::where('title', 'gestor')->pluck('id'));
        Sanctum::actingAs($gestor);

        $id = $this->postJson('/api/reecadastro/periodos', [
            'ano' => 2027,
            'semestre' => 1,
            'data_inicio' => '2027-02-01',
            'data_fim' => '2027-02-28',
            'cronograma_ate' => '2027-03-15',
        ])
            ->assertCreated()
            ->assertJsonPath('data.cronograma_ate', '2027-03-15')
            ->assertJsonPath('data.prazo_cronograma_ate', '2027-03-15')
            ->json('data.id');

        // Antes do fim do recadastro nao vale, nem quando so a data muda.
        $this->putJson("/api/reecadastro/periodos/{$id}", ['cronograma_ate' => '2027-02-20'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('cronograma_ate');

        $this->putJson("/api/reecadastro/periodos/{$id}", ['data_fim' => '2027-03-10', 'cronograma_ate' => '2027-03-05'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('cronograma_ate');

        // Vazio: o cronograma vai ate o fim do recadastro.
        $this->putJson("/api/reecadastro/periodos/{$id}", ['cronograma_ate' => null])
            ->assertOk()
            ->assertJsonPath('data.cronograma_ate', null)
            ->assertJsonPath('data.prazo_cronograma_ate', '2027-02-28');
    }
}
