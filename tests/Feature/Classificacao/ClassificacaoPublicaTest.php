<?php

namespace Tests\Feature\Classificacao;

use App\Models\Inscricao;
use App\Models\InscricaoInstituicoes;
use App\Models\Instituicao;
use App\Models\Linha;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * TESTE FUNCIONAL da fila publica da lista de espera.
 *
 * A tela e aberta a qualquer pessoa, entao o que importa aqui e o recorte: quem
 * entra na fila, em que ordem, e o que a API deixa sair sobre cada estudante.
 */
class ClassificacaoPublicaTest extends TestCase
{
    use RefreshDatabase;

    private function inscricaoNaLinha(Linha $linha, string $status, string $criadaEm, string $nome): Inscricao
    {
        $instituicao = Instituicao::factory()->create(['linhas_ids' => [$linha->id]]);

        $inscricao = Inscricao::factory()->create([
            'name' => $nome,
            'status' => $status,
            'created_at' => $criadaEm,
        ]);

        InscricaoInstituicoes::factory()->create([
            'inscricao_id' => $inscricao->id,
            'instituicao_id' => $instituicao->id,
        ]);

        return $inscricao;
    }

    public function test_a_fila_e_publica_e_ordenada_por_data_de_inscricao(): void
    {
        $linha = Linha::factory()->create();

        $this->inscricaoNaLinha($linha, 'Em analise', '2026-03-10 09:00:00', 'Carlos Eduardo Lima');
        $this->inscricaoNaLinha($linha, 'Em analise', '2026-02-04 09:00:00', 'Ana Paula Ribeiro Souza');

        $resposta = $this->getJson("/api/classificacao/{$linha->id}");

        $resposta->assertOk();
        $this->assertSame(2, $resposta->json('data.total'));
        $this->assertSame(
            ['Ana Paula Ribeiro Souza', 'Carlos Eduardo Lima'],
            array_column($resposta->json('data.classificacao'), 'name'),
        );
        $this->assertSame([1, 2], array_column($resposta->json('data.classificacao'), 'posicao'));
    }

    public function test_o_nome_completo_e_exibido_mas_dado_pessoal_nao_sai_da_api(): void
    {
        $linha = Linha::factory()->create();
        $inscricao = $this->inscricaoNaLinha($linha, 'Em analise', '2026-02-04 09:00:00', 'Ana Paula Ribeiro Souza');

        $resposta = $this->getJson("/api/classificacao/{$linha->id}");

        $resposta->assertOk();
        // O nome vai inteiro, sem mascara: e o que a SEDUC decidiu publicar.
        $resposta->assertJsonPath('data.classificacao.0.name', 'Ana Paula Ribeiro Souza');
        $resposta->assertJsonMissing(['cpf' => $inscricao->cpf]);
        $resposta->assertJsonMissing(['email' => $inscricao->email]);
        $resposta->assertJsonMissing(['phone' => $inscricao->phone]);
        $resposta->assertJsonMissing(['address' => $inscricao->address]);
    }

    public function test_so_entra_na_fila_quem_terminou_a_inscricao_e_ainda_espera(): void
    {
        $linha = Linha::factory()->create();

        $this->inscricaoNaLinha($linha, 'Em analise', '2026-02-04 09:00:00', 'Na fila');
        $this->inscricaoNaLinha($linha, 'Incompleto', '2026-01-02 09:00:00', 'Rascunho abandonado');
        $this->inscricaoNaLinha($linha, 'Aprovado', '2026-01-03 09:00:00', 'Ja aprovado');
        $this->inscricaoNaLinha($linha, 'Rejeitado', '2026-01-04 09:00:00', 'Rejeitado');

        $resposta = $this->getJson("/api/classificacao/{$linha->id}");

        $resposta->assertOk();
        $this->assertSame(['Na fila'], array_column($resposta->json('data.classificacao'), 'name'));
    }

    public function test_a_fila_traz_apenas_quem_estuda_em_instituicao_atendida_pela_linha(): void
    {
        $linha = Linha::factory()->create();
        $outraLinha = Linha::factory()->create();

        $this->inscricaoNaLinha($linha, 'Em analise', '2026-02-04 09:00:00', 'Da linha consultada');
        $this->inscricaoNaLinha($outraLinha, 'Em analise', '2026-01-04 09:00:00', 'De outra linha');

        $resposta = $this->getJson("/api/classificacao/{$linha->id}");

        $resposta->assertOk();
        $this->assertSame(['Da linha consultada'], array_column($resposta->json('data.classificacao'), 'name'));
    }

    public function test_instituicao_atendida_por_duas_linhas_aparece_nas_duas_filas(): void
    {
        $centro = Linha::factory()->create();
        $noturna = Linha::factory()->create();

        $instituicao = Instituicao::factory()->create(['linhas_ids' => [$centro->id, $noturna->id]]);
        $inscricao = Inscricao::factory()->create(['name' => 'Ana Paula', 'status' => 'Em analise']);
        InscricaoInstituicoes::factory()->create([
            'inscricao_id' => $inscricao->id,
            'instituicao_id' => $instituicao->id,
        ]);

        $this->getJson("/api/classificacao/{$centro->id}")->assertJsonPath('data.classificacao.0.name', 'Ana Paula');
        $this->getJson("/api/classificacao/{$noturna->id}")->assertJsonPath('data.classificacao.0.name', 'Ana Paula');
    }

    public function test_linha_sem_fila_responde_lista_vazia(): void
    {
        $linha = Linha::factory()->create();

        $resposta = $this->getJson("/api/classificacao/{$linha->id}");

        $resposta->assertOk();
        $this->assertSame(0, $resposta->json('data.total'));
        $this->assertSame([], $resposta->json('data.classificacao'));
    }

    public function test_linha_inexistente_responde_404(): void
    {
        $this->getJson('/api/classificacao/999')->assertNotFound();
    }

    public function test_as_linhas_da_consulta_sao_publicas_e_sem_dado_de_gestao(): void
    {
        Linha::factory()->create(['name' => 'Linha Centro', 'max_capacity' => 44]);

        $resposta = $this->getJson('/api/classificacao/linhas');

        $resposta->assertOk();
        $resposta->assertJsonPath('data.0.name', 'Linha Centro');
        $resposta->assertJsonMissingPath('data.0.max_capacity');
    }
}
