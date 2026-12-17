<?php

namespace Tests\Feature\Presenca;

use App\Models\Chamada;
use App\Models\DiaSemOperacao;
use App\Models\Estudante;
use App\Models\Frequencia;
use App\Models\HorarioViagem;
use App\Models\Linha;
use App\Models\Presenca;
use App\Models\Viagem;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CenarioPresenca;
use Tests\TestCase;

/**
 * Diario de classe: a situacao de cada dia do mes, por estudante.
 *
 * Novembro de 2026 comeca num domingo, entao 02/11 e segunda-feira. O
 * estudante destes testes so usa o onibus na segunda e na quarta, e a linha
 * dele roda de segunda a sexta na primeira semana do mes.
 */
class DiarioFrequenciaTest extends TestCase
{
    use CenarioPresenca, RefreshDatabase;

    private Linha $linha;

    private Estudante $estudante;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->travelTo($this->local('2026-11-20 12:00:00'));

        $this->linha = Linha::factory()->create();
        $this->estudante = $this->estudanteComConta($this->linha);
        // Gravado como texto de proposito: o JSON aceita os dois formatos.
        $this->estudante->forceFill([
            'days_of_week' => ['1', '3'],
            'created_at' => $this->local('2026-10-01 08:00:00'),
        ])->save();

        foreach (['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06'] as $dia) {
            $this->viagem($dia);
        }
    }

    private function viagem(string $dia, string $status = Viagem::PROGRAMADA): Viagem
    {
        return Viagem::create([
            'linha_id' => $this->linha->id,
            'sentido' => HorarioViagem::IDA,
            'data' => $dia,
            'horario_saida' => '17:30:00',
            'janela_inicio' => $this->local("{$dia} 17:00:00"),
            'janela_fim' => $this->local("{$dia} 18:00:00"),
            'status' => $status,
        ]);
    }

    private function presenca(string $dia): void
    {
        Presenca::create([
            'estudante_id' => $this->estudante->id,
            'viagem_id' => Viagem::whereDate('data', $dia)->value('id'),
            'metodo' => Presenca::DISPOSITIVO,
            'registrada_em' => $this->local("{$dia} 17:20:00"),
        ]);
    }

    /** @return array<string, string> data => situacao */
    private function diarioDoEstudante(): array
    {
        Sanctum::actingAs($this->estudante->user);

        $diario = $this->getJson('/api/me/frequencia?mes=2026-11')->assertOk()->json('data');

        return array_combine(array_column($diario['dias'], 'data'), $diario['situacoes']);
    }

    public function test_falta_so_conta_nos_dias_que_o_estudante_escolheu(): void
    {
        $this->presenca('2026-11-02');

        $dias = $this->diarioDoEstudante();

        $this->assertSame('presente', $dias['2026-11-02']);
        $this->assertSame('nao_usa', $dias['2026-11-03']);
        $this->assertSame('falta', $dias['2026-11-04']);
        $this->assertSame('nao_usa', $dias['2026-11-05']);
        $this->assertSame('nao_usa', $dias['2026-11-06']);
        // Segunda sem viagem da linha: nao houve o que perder.
        $this->assertSame('sem_viagem', $dias['2026-11-09']);
        $this->assertSame('futuro', $dias['2026-11-23']);

        $this->getJson('/api/me/frequencia?mes=2026-11')
            ->assertJsonPath('data.dias_semana', [1, 3])
            ->assertJsonPath('data.totais.presencas', 1)
            ->assertJsonPath('data.totais.faltas', 1)
            ->assertJsonPath('data.totais.percentual_presenca', 50);
    }

    public function test_quem_embarca_num_dia_que_nao_costuma_usar_conta_presenca(): void
    {
        $this->presenca('2026-11-05');

        $this->assertSame('presente', $this->diarioDoEstudante()['2026-11-05']);
    }

    public function test_feriado_nao_vira_falta_e_aparece_no_cabecalho(): void
    {
        $this->presenca('2026-11-02');
        DiaSemOperacao::create(['data' => '2026-11-04', 'motivo' => 'Ponto facultativo']);

        Sanctum::actingAs($this->estudante->user);
        $diario = $this->getJson('/api/me/frequencia?mes=2026-11')->assertOk()->json('data');

        $this->assertSame('feriado', $diario['situacoes'][3]);
        $this->assertSame('Ponto facultativo', $diario['dias'][3]['feriado']);
        $this->assertSame(0, $diario['totais']['faltas']);
    }

    public function test_dia_sem_operacao_de_outra_linha_nao_vale_para_esta(): void
    {
        DiaSemOperacao::create([
            'data' => '2026-11-04',
            'linha_id' => Linha::factory()->create()->id,
            'motivo' => 'Manutencao da outra van',
        ]);

        $this->assertSame('falta', $this->diarioDoEstudante()['2026-11-04']);
    }

    public function test_viagem_cancelada_nao_gera_falta(): void
    {
        Viagem::whereDate('data', '2026-11-04')->update(['status' => Viagem::CANCELADA]);

        $this->assertSame('sem_viagem', $this->diarioDoEstudante()['2026-11-04']);
    }

    public function test_antes_do_cadastro_e_o_dia_de_hoje_nao_contam_falta(): void
    {
        $this->travelTo($this->local('2026-11-04 10:00:00'));
        $this->estudante->forceFill(['created_at' => $this->local('2026-11-03 09:00:00')])->save();

        $dias = $this->diarioDoEstudante();

        $this->assertSame('antes', $dias['2026-11-02']);
        $this->assertSame('hoje', $dias['2026-11-04']);
        $this->assertSame('futuro', $dias['2026-11-05']);
    }

    public function test_chamada_do_motorista_conta_como_registro(): void
    {
        $chamada = Chamada::factory()->create(['linha_id' => $this->linha->id, 'data' => '2026-11-02']);
        Frequencia::factory()->create([
            'chamada_id' => $chamada->id,
            'estudante_id' => $this->estudante->id,
            'situacao' => Frequencia::JUSTIFICADA,
        ]);

        $this->assertSame('justificada', $this->diarioDoEstudante()['2026-11-02']);
    }

    public function test_responsavel_ve_o_diario_da_linha_so_com_os_ativos(): void
    {
        $this->presenca('2026-11-02');
        $inativo = $this->estudanteComConta($this->linha, 'Inativo');
        Sanctum::actingAs($this->usuario('gestor'));

        $diario = $this->getJson("/api/presencas/diario?linha_id={$this->linha->id}&mes=2026-11")
            ->assertOk()
            ->assertJsonPath('data.mes', '2026-11')
            ->assertJsonPath('data.linha.id', $this->linha->id)
            ->assertJsonCount(30, 'data.dias')
            ->assertJsonPath('data.dias.1.com_viagem', true)
            ->assertJsonPath('data.dias.8.com_viagem', false)
            ->json('data');

        $this->assertSame([$this->estudante->id], array_column($diario['estudantes'], 'id'));
        $this->assertNotContains($inativo->id, array_column($diario['estudantes'], 'id'));
        $this->assertSame('presente', $diario['estudantes'][0]['situacoes'][1]);
        $this->assertSame('falta', $diario['estudantes'][0]['situacoes'][3]);
    }

    public function test_estudante_nao_ve_o_diario_da_linha(): void
    {
        Sanctum::actingAs($this->estudante->user);

        $this->getJson("/api/presencas/diario?linha_id={$this->linha->id}")->assertForbidden();
    }

    public function test_mes_invalido_e_recusado(): void
    {
        Sanctum::actingAs($this->estudante->user);

        $this->getJson('/api/me/frequencia?mes=11-2026')
            ->assertStatus(422)
            ->assertJsonValidationErrors('mes');
    }
}
