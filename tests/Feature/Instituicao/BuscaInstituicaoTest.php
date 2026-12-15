<?php

namespace Tests\Feature\Instituicao;

use App\Models\Instituicao;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BuscaInstituicaoTest extends TestCase
{
    use RefreshDatabase;

    public function test_busca_por_nome_em_todo_o_cadastro_com_paginacao(): void
    {
        Instituicao::create(['name' => 'Faculdade do Bairro']);
        foreach (range(1, 16) as $numero) {
            Instituicao::create(['name' => sprintf('Universidade Campus %02d', $numero)]);
        }

        $this->getJson('/api/instituicao')
            ->assertOk()
            ->assertJsonCount(15, 'data')
            ->assertJsonMissingPath('meta');

        $this->getJson('/api/instituicao?search=Campus&page=2&per_page=15')
            ->assertOk()
            ->assertJsonPath('meta.total', 16)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('data.0.name', 'Universidade Campus 16');

        $this->getJson('/api/instituicao?search=Inexistente')
            ->assertOk()
            ->assertJsonPath('meta.total', 0)
            ->assertJsonCount(0, 'data');
    }
}
