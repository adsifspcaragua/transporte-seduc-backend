<?php

namespace Tests\Feature\Importacao;

use App\Models\Curso;
use App\Models\DocumentacaoReecadastro;
use App\Models\Estudante;
use App\Models\Inscricao;
use App\Models\Instituicao;
use App\Models\Linha;
use App\Models\PeriodoReecadastro;
use App\Models\SolicitacaoReecadastro;
use App\Services\Importacao\ImportacaoUnibus1;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * TESTE FUNCIONAL da importacao do UNIBUS 1.
 *
 * O banco de origem e simulado no banco de teste com o prefixo u1_, com as
 * colunas que o UNIBUS 1 usa, e os PDFs numa pasta temporaria.
 */
class ImportacaoUnibus1Test extends TestCase
{
    use RefreshDatabase;

    private const TABELAS = ['lines', 'instituicaos', 'estudantes', 'solicitacaos', 'documentacaos', 'inscricaos', 'inscricao_instituicaos'];

    private const CPF = '52998224725';

    private string $pasta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->usarOrigemDeTeste();
        $this->criarOrigem();

        $this->pasta = sys_get_temp_dir().'/unibus1-teste-'.Str::random(8);
        File::makeDirectory($this->pasta);
        config(['services.unibus1.arquivos' => $this->pasta]);

        Storage::fake('local');

        $this->origem()->table('lines')->insert(['id' => 1, 'name' => 'Linha 14', 'description' => 'Linha 14 (UNIP)']);
        $this->origem()->table('instituicaos')->insert(['id' => 1, 'name' => 'UNIP']);
    }

    protected function tearDown(): void
    {
        // Um teste pode trocar a conexao; sem o prefixo, o drop abaixo apagaria
        // as tabelas deste sistema.
        $this->usarOrigemDeTeste();

        foreach (self::TABELAS as $tabela) {
            Schema::connection('unibus1')->dropIfExists($tabela);
        }

        File::deleteDirectory($this->pasta);

        parent::tearDown();
    }

    public function test_simulacao_nao_grava_nem_copia_nada(): void
    {
        $id = $this->estudanteOrigem();
        $this->recadastroOrigem($id, 'Homologado');
        $this->documentoOrigem($id, 'Comprovante de Residência', 'comprovante_residencia.pdf');

        $resultado = $this->importar(gravar: false);

        $this->assertSame(1, $resultado['contagem']['Estudantes']['criados']);
        $this->assertSame(0, Estudante::count());
        $this->assertSame(0, Inscricao::count());
        $this->assertSame(0, Linha::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_estudante_vira_inscricao_aprovada_e_estudante_ativo(): void
    {
        $this->estudanteOrigem();

        $this->importar();

        $estudante = Estudante::where('cpf', self::CPF)->firstOrFail();
        $this->assertSame('Aprovado', $estudante->status);
        $this->assertSame('Ativo', $estudante->situacao);
        $this->assertSame([1, 2, 3], $estudante->days_of_week);
        $this->assertSame('maria@exemplo.com', $estudante->email);
        $this->assertSame('12991234567', $estudante->phone);
        $this->assertSame('Linha 14', Linha::find($estudante->linha_id)->name);
        $this->assertSame('UNIP', $estudante->instituicao->name);
        $this->assertSame('2026-07-16 03:00:00', $estudante->getRawOriginal('created_at'), 'Hora de Brasilia vira UTC.');

        $inscricao = $estudante->inscricao;
        $this->assertSame('Aprovado', $inscricao->status);
        $this->assertStringContainsString('protocolo 1006', $inscricao->observation);

        $academico = $inscricao->inscricao_instituicao;
        $this->assertSame(2, (int) $academico->shift);
        $this->assertSame('2029-12-31', (string) $academico->expected_completion);
        $this->assertSame('Medicina Veterinária', $academico->course);
        $this->assertSame('50% prouni', $academico->scholarship_type);
        $this->assertSame('11665000', $inscricao->cep);
        $this->assertSame('Caraguatatuba', $inscricao->city);
        $this->assertSame([1, 2, 3], $academico->days_of_week);

        $this->assertTrue(Curso::where('name', 'Medicina Veterinária')->exists());
        $this->assertSame([$estudante->linha_id], Instituicao::where('name', 'UNIP')->first()->linhas_ids);
        $this->assertSame(44, (int) Linha::first()->max_capacity);
    }

    public function test_recadastro_homologado_traz_os_documentos_para_o_disco_privado(): void
    {
        $id = $this->estudanteOrigem();
        $this->recadastroOrigem($id, 'Homologado', ['comprovante_titularidade' => 'terceiros']);
        $origem = $this->documentoOrigem($id, 'Comprovante de Residência', 'comprovante_residencia.pdf');
        $this->documentoOrigem($id, 'Identidade do Dono do Imóvel', 'identidade_dono.pdf');

        $resultado = $this->importar();

        $periodo = PeriodoReecadastro::firstOrFail();
        $this->assertSame([2026, 2, 'Fechado'], [(int) $periodo->ano, (int) $periodo->semestre, $periodo->status]);
        $this->assertSame('2026-07-20', $periodo->data_inicio->toDateString());

        $solicitacao = SolicitacaoReecadastro::firstOrFail();
        $this->assertSame('Aprovado', $solicitacao->status);
        $this->assertSame('2026-07-20 13:00:00', $solicitacao->getRawOriginal('enviada_em'), 'Hora de Brasilia vira UTC.');
        $this->assertNotNull($solicitacao->analisado_em);
        $this->assertStringContainsString('no nome de terceiros', $solicitacao->observacoes);

        $estudanteId = Estudante::where('cpf', self::CPF)->value('id');
        $documentos = DocumentacaoReecadastro::orderBy('type')->get();
        $this->assertSame(['comprovante_residencia', 'identidade_dono'], $documentos->pluck('type')->all());
        $this->assertSame(['Aprovado', 'Aprovado'], $documentos->pluck('status')->all());

        $caminho = "reecadastro/2026-2/{$estudanteId}/comprovante_residencia.pdf";
        $this->assertSame($caminho, $documentos->first()->file_path);
        Storage::disk('local')->assertExists($caminho);
        $this->assertSame(file_get_contents($origem), Storage::disk('local')->get($caminho));
        $this->assertFileExists($origem, 'O arquivo do UNIBUS 1 so e lido, nunca movido.');
        $this->assertSame(2, $resultado['arquivos']['copiados']);
    }

    public function test_recadastro_rejeitado_fica_no_historico_e_o_estudante_segue_ativo(): void
    {
        // No UNIBUS 1 a rejeicao so devolve o recadastro para o aluno corrigir.
        $id = $this->estudanteOrigem();
        $this->recadastroOrigem($id, 'Rejeitado');
        $this->documentoOrigem($id, 'Cronograma de Aulas', 'cronograma_aulas.pdf');

        $this->importar();

        $estudante = Estudante::where('cpf', self::CPF)->firstOrFail();
        $this->assertSame('Aprovado', $estudante->status);
        $this->assertSame('Ativo', $estudante->situacao);
        $this->assertSame('Rejeitado', SolicitacaoReecadastro::value('status'));
        $this->assertSame('Rejeitado', DocumentacaoReecadastro::value('status'));
    }

    public function test_rodar_de_novo_nao_duplica_e_atualiza_o_que_mudou(): void
    {
        $id = $this->estudanteOrigem();
        $this->recadastroOrigem($id, 'Homologado');
        $this->documentoOrigem($id, 'Comprovante de Residência', 'comprovante_residencia.pdf');
        $this->importar();

        $this->origem()->table('estudantes')->where('id', $id)->update(['email' => 'Maria.Nova@Exemplo.com']);
        $resultado = $this->importar();

        $this->assertSame(1, Estudante::count());
        $this->assertSame(1, Inscricao::count());
        $this->assertSame(1, Linha::count());
        $this->assertSame(1, SolicitacaoReecadastro::count());
        $this->assertSame(1, DocumentacaoReecadastro::count());
        $this->assertSame('maria.nova@exemplo.com', Estudante::value('email'));
        $this->assertSame(1, $resultado['contagem']['Estudantes']['atualizados']);
        $this->assertSame(1, $resultado['contagem']['Linhas']['sem_mudanca']);
        $this->assertSame(['copiados' => 0, 'ja_existiam' => 1], $resultado['arquivos']);
    }

    public function test_lista_de_espera_nao_vem_para_nao_prender_o_cpf(): void
    {
        // No UNIBUS 1 o recusado pode se inscrever de novo; aqui a inscricao
        // rejeitada bloquearia o CPF na area do estudante.
        $this->estudanteOrigem();
        $this->inscricaoOrigem(['cpf' => '111.444.777-35', 'email' => 'joao@exemplo.com']);

        $resultado = $this->importar();

        $this->assertFalse(Inscricao::where('cpf', '11144477735')->exists());
        $this->assertSame(1, Inscricao::count(), 'So a inscricao aprovada do estudante.');
        $this->assertSame(1, $resultado['contagem']['Inscrições da lista de espera']['ignorados']);
    }

    public function test_corrige_telefone_e_email_que_o_unibus1_aceitava(): void
    {
        $this->estudanteOrigem(['phone' => '(98) 12345-67']);
        $this->estudanteOrigem(['cpf' => '111.444.777-35', 'email' => 'Joao@icloud', 'phone' => '91234-5678;  3882-1234']);
        $this->estudanteOrigem(['cpf' => '390.533.447-05', 'email' => 'ana@exemplo.com', 'phone' => '(77) 9123-4567', 'has_scholarship' => false, 'scholarship_type' => 'Não', 'address' => 'Rua sem CEP, 5']);
        $this->estudanteOrigem(['cpf' => '153.509.460-56', 'email' => 'bia@exemplo.com', 'phone' => '(98) 12345-6798']);

        $resultado = $this->importar();

        $this->assertSame('12981234567', Estudante::where('cpf', self::CPF)->value('phone'), 'Sem DDD: ganha o 12.');

        $joao = Estudante::where('cpf', '11144477735')->firstOrFail();
        $this->assertSame('12912345678', $joao->phone);
        $this->assertSame('joao@icloud.com', $joao->email);
        $this->assertSame('joao@icloud.com', $joao->inscricao->email);
        $this->assertStringContainsString('Outro telefone: (12) 3882-1234.', $joao->observation);

        $ana = Estudante::where('cpf', '39053344705')->firstOrFail();
        $this->assertSame('77991234567', $ana->phone, 'Celular antigo: ganha o nono digito.');
        $this->assertNull($ana->inscricao->inscricao_instituicao->scholarship_type, 'Sem bolsa: o "Não" do UNIBUS 1 nao vira tipo de bolsa.');
        $this->assertNull($ana->inscricao->cep);
        $this->assertSame('98123456798', Estudante::where('cpf', '15350946056')->value('phone'), 'Sem correcao segura: fica como estava.');

        $this->assertContains('1 e-mail(s) com domínio incompleto corrigido(s) (ex.: @icloud para @icloud.com).', $resultado['avisos']);
        $this->assertContains('1 telefone(s) em formato que não dá para corrigir com segurança: vieram como estavam, o estudante confirma no recadastro.', $resultado['avisos']);
    }

    public function test_observacao_longa_e_cortada_na_palavra_e_fica_inteira_na_inscricao(): void
    {
        $texto = trim(str_repeat('Aluno trocou de linha no meio do semestre. ', 8));
        $this->estudanteOrigem(['observation' => $texto]);

        $this->importar();

        $estudante = Estudante::where('cpf', self::CPF)->firstOrFail();
        $this->assertLessThanOrEqual(255, mb_strlen($estudante->observation));
        $this->assertStringEndsWith(' … (texto completo na inscrição)', $estudante->observation);
        $antes = Str::before($estudante->observation, ' … (texto completo');
        $this->assertStringStartsWith($antes.' ', $texto, 'Corta numa palavra inteira.');
        $this->assertStringContainsString($texto, $estudante->inscricao->observation);
    }

    public function test_linha_nova_nunca_fica_abaixo_de_quem_ja_usa(): void
    {
        $this->estudanteOrigem();
        $this->estudanteOrigem(['cpf' => '111.444.777-35', 'email' => 'joao@exemplo.com']);

        $this->importar(capacidade: 1);

        $this->assertSame(2, (int) Linha::first()->max_capacity);
    }

    public function test_recusa_origem_que_aponta_para_o_proprio_banco(): void
    {
        $padrao = config('database.default');
        config(['database.connections.unibus1' => config("database.connections.{$padrao}")]);
        DB::purge('unibus1');

        $this->expectException(RuntimeException::class);

        $this->importar();
    }

    private function usarOrigemDeTeste(): void
    {
        $padrao = config('database.default');
        config(['database.connections.unibus1' => array_merge(config("database.connections.{$padrao}"), ['prefix' => 'u1_'])]);
        DB::purge('unibus1');
    }

    /** @return array{contagem: array<string, array<string, int>>, arquivos: array<string, int>, avisos: list<string>} */
    private function importar(bool $gravar = true, int $capacidade = 44): array
    {
        return app(ImportacaoUnibus1::class)->executar($gravar, $capacidade);
    }

    private function origem(): Connection
    {
        return DB::connection('unibus1');
    }

    private function estudanteOrigem(array $dados = []): int
    {
        return $this->origem()->table('estudantes')->insertGetId(array_merge([
            'name' => 'Maria da Silva',
            'email' => 'Maria@Exemplo.com',
            'rg' => '12.345.678-9',
            'cpf' => '529.982.247-25',
            'birth_date' => '2004-05-10',
            'phone' => '(12) 99123-4567',
            'address' => 'R: das Flores, 10 - Centro CEP: 11.665-000',
            'father_name' => 'José da Silva',
            'mother_name' => 'Ana da Silva',
            'course' => 'Medicina Veterinária',
            'semester' => 4,
            'periodo' => 'noite',
            'year_completion' => '2029',
            'instituicao_id' => '1',
            'days_of_week' => json_encode(['Segunda', 'Terça', 'Quarta']),
            'line_id' => 1,
            'port' => '1006',
            'has_scholarship' => true,
            'scholarship_type' => '50% prouni',
            'status' => '0',
            'created_at' => '2026-07-16 00:00:00',
            'updated_at' => '2026-07-16 00:00:00',
        ], $dados));
    }

    private function recadastroOrigem(int $estudanteId, string $status, array $dados = []): void
    {
        $this->origem()->table('solicitacaos')->insert(array_merge([
            'estudante_id' => $estudanteId,
            'status' => $status,
            'aceite_veracidade' => true,
            'aceite_ciencia' => true,
            'created_at' => '2026-07-20 10:00:00',
            'updated_at' => '2026-07-25 15:00:00',
        ], $dados));
    }

    private function documentoOrigem(int $estudanteId, string $tipo, string $arquivo): string
    {
        $relativo = "re-registrations/Maria da Silva - {$estudanteId}/{$arquivo}";
        File::ensureDirectoryExists(dirname("{$this->pasta}/{$relativo}"));
        File::put("{$this->pasta}/{$relativo}", "%PDF-1.4 {$tipo}");

        $this->origem()->table('documentacaos')->insert([
            'estudante_id' => $estudanteId,
            'tipo' => $tipo,
            'arquivo_path' => $relativo,
            'created_at' => '2026-07-20 10:05:00',
            'updated_at' => '2026-07-20 10:05:00',
        ]);

        return "{$this->pasta}/{$relativo}";
    }

    private function inscricaoOrigem(array $dados): void
    {
        $this->origem()->table('inscricaos')->insert(array_merge([
            'name' => 'João Souza',
            'birth_date' => '2005-01-01',
            'phone' => '12988887777',
            'address' => 'Rua B',
            'status' => 'recusado',
            'motivo_recusa' => 'Fora da área atendida.',
            'created_at' => '2026-08-01 09:00:00',
            'updated_at' => '2026-08-02 09:00:00',
        ], $dados));
    }

    private function criarOrigem(): void
    {
        $schema = Schema::connection('unibus1');

        foreach (self::TABELAS as $tabela) {
            $schema->dropIfExists($tabela);
        }

        $schema->create('lines', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('description')->nullable();
            $table->timestamps();
        });

        $schema->create('instituicaos', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        $schema->create('estudantes', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('rg')->nullable();
            $table->string('cpf');
            $table->date('birth_date')->nullable();
            $table->string('phone');
            $table->string('address');
            $table->string('father_name');
            $table->string('mother_name');
            $table->string('course');
            $table->integer('semester');
            $table->string('periodo')->nullable();
            $table->string('year_completion');
            $table->string('instituicao_id')->nullable();
            $table->longText('days_of_week')->nullable();
            $table->bigInteger('line_id');
            $table->string('port');
            $table->boolean('has_scholarship');
            $table->string('scholarship_type')->nullable();
            $table->longText('observation')->nullable();
            $table->string('status');
            $table->timestamps();
        });

        $schema->create('solicitacaos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('estudante_id');
            $table->text('observacao')->nullable();
            $table->longText('pendencias')->nullable();
            $table->boolean('prazo_matricula')->default(false);
            $table->boolean('prazo_cronograma')->default(false);
            $table->string('comprovante_titularidade')->nullable();
            $table->boolean('aceite_veracidade')->default(false);
            $table->boolean('aceite_ciencia')->default(false);
            $table->string('status');
            $table->timestamps();
        });

        $schema->create('documentacaos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('estudante_id');
            $table->string('tipo');
            $table->string('arquivo_path');
            $table->timestamps();
        });

        $schema->create('inscricaos', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('cpf')->nullable();
            $table->string('rg')->nullable();
            $table->date('birth_date')->nullable();
            $table->string('father_name')->nullable();
            $table->string('mother_name')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('cep')->nullable();
            $table->string('address')->nullable();
            $table->string('neighborhood')->nullable();
            $table->string('city')->nullable();
            $table->string('number')->nullable();
            $table->string('status')->default('incomplete');
            $table->text('motivo_recusa')->nullable();
            $table->integer('inscricao_instituicao_id')->nullable();
            $table->timestamps();
        });

        $schema->create('inscricao_instituicaos', function (Blueprint $table) {
            $table->id();
            $table->string('course')->nullable();
            $table->string('semester');
            $table->string('outra_instituicao')->nullable();
            $table->string('periodo')->nullable();
            $table->integer('shift')->nullable();
            $table->integer('line_id');
            $table->timestamps();
        });
    }
}
