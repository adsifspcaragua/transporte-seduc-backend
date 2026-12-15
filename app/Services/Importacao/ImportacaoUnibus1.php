<?php

namespace App\Services\Importacao;

use App\Models\Curso;
use App\Models\DocumentacaoReecadastro;
use App\Models\Estudante;
use App\Models\Inscricao;
use App\Models\InscricaoInstituicoes;
use App\Models\Instituicao;
use App\Models\Linha;
use App\Models\PeriodoReecadastro;
use App\Models\SolicitacaoReecadastro;
use App\Services\Auditoria\AuditoriaService;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Traz os dados do UNIBUS 1 (sistema anterior) para este sistema.
 *
 * O banco do UNIBUS 1 e os arquivos dele so sao lidos. Pode rodar de novo ate a
 * troca de sistema: cada registro e achado pela chave natural (CPF, nome da
 * linha, nome da instituicao, estudante + periodo, solicitacao + tipo), entao
 * nada duplica e o que mudou la e atualizado aqui. Sem gravar, tudo e desfeito
 * no fim (simulacao) e nenhum arquivo e copiado.
 */
class ImportacaoUnibus1
{
    public const CONEXAO = 'unibus1';

    /** Como o UNIBUS 1 grava os dias (nome) e como este sistema guarda (Carbon::dayOfWeek). */
    private const DIAS = [
        'domingo' => 0,
        'segunda' => 1,
        'terça' => 2,
        'terca' => 2,
        'quarta' => 3,
        'quinta' => 4,
        'sexta' => 5,
        'sábado' => 6,
        'sabado' => 6,
    ];

    /** Periodo do curso no UNIBUS 1 => turno daqui (1 matutino, 2 noturno). */
    private const TURNOS = ['manha' => 1, 'noite' => 2];

    private const STATUS_RECADASTRO = [
        'Homologado' => 'Aprovado',
        'Rejeitado' => 'Rejeitado',
        'Em Analise' => 'Em analise',
        'Em Pendência' => 'Pendencia',
        'pending' => 'Pendente',
    ];

    private const TITULARIDADE = [
        'proprio' => 'no nome do próprio estudante',
        'responsavel' => 'no nome do responsável',
        'terceiros' => 'no nome de terceiros',
    ];

    private Connection $origem;

    private bool $gravar = false;

    /** @var array<string, array{criados: int, atualizados: int, sem_mudanca: int, ignorados: int}> */
    private array $contagem = [];

    /** @var list<string> */
    private array $avisos = [];

    /** @var array{copiados: int, ja_existiam: int} */
    private array $arquivos = ['copiados' => 0, 'ja_existiam' => 0];

    private int $telefonesForaDoPadrao = 0;

    public function __construct(
        private readonly AuditoriaService $auditoria,
    ) {}

    /**
     * @return array{contagem: array<string, array{criados: int, atualizados: int, sem_mudanca: int, ignorados: int}>, arquivos: array{copiados: int, ja_existiam: int}, avisos: list<string>}
     */
    public function executar(bool $gravar, int $capacidadePadrao = 44): array
    {
        $this->origem = DB::connection(self::CONEXAO);
        $this->garantirOrigemSeparada();

        $this->gravar = $gravar;
        $this->contagem = [];
        $this->avisos = [];
        $this->arquivos = ['copiados' => 0, 'ja_existiam' => 0];
        $this->telefonesForaDoPadrao = 0;

        DB::beginTransaction();

        try {
            $linhas = $this->importarLinhas($capacidadePadrao);
            $instituicoes = $this->importarInstituicoes($linhas);
            $this->importarCursos();
            $estudantes = $this->importarEstudantes($linhas, $instituicoes);
            $this->importarRecadastros($estudantes);
            $this->importarInscricoesRecusadas($instituicoes);

            if ($this->telefonesForaDoPadrao > 0) {
                $this->avisos[] = "{$this->telefonesForaDoPadrao} telefone(s) sem DDD ou com mais de um número: vieram só com os dígitos, confira no cadastro.";
            }

            if ($gravar) {
                $this->auditoria->registrar(null, 'importacao.unibus1', null, [
                    'contagem' => $this->contagem,
                    'arquivos' => $this->arquivos,
                ]);

                DB::commit();
            } else {
                DB::rollBack();
            }
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return [
            'contagem' => $this->contagem,
            'arquivos' => $this->arquivos,
            'avisos' => $this->avisos,
        ];
    }

    /**
     * Uma origem mal configurada apontando para o proprio banco faria a
     * importacao ler o que acabou de gravar.
     */
    private function garantirOrigemSeparada(): void
    {
        $destino = DB::connection();

        if ($this->origem->getDatabaseName() === $destino->getDatabaseName()
            && $this->origem->getTablePrefix() === $destino->getTablePrefix()
            && $this->origem->getConfig('host') === $destino->getConfig('host')) {
            throw new RuntimeException('A conexão unibus1 aponta para o banco deste sistema. Configure UNIBUS1_DB_* com o banco do UNIBUS 1.');
        }
    }

    /**
     * @return array<int, int> id da linha no UNIBUS 1 => id aqui
     */
    private function importarLinhas(int $capacidadePadrao): array
    {
        $ocupacao = $this->origem->table('estudantes')
            ->selectRaw('line_id, count(*) as total')
            ->groupBy('line_id')
            ->pluck('total', 'line_id');

        $mapa = [];

        foreach ($this->origem->table('lines')->orderBy('id')->get() as $origem) {
            $linha = Linha::firstOrNew(['name' => trim($origem->name)]);
            $linha->description = $this->texto($origem->description);
            $ocupadas = (int) ($ocupacao[$origem->id] ?? 0);

            if (! $linha->exists) {
                // A capacidade nao existe no UNIBUS 1. Nunca abaixo de quem ja usa
                // a linha, senao a regra de vaga travaria o cadastro deles.
                $linha->max_capacity = max($capacidadePadrao, $ocupadas);
                $this->datas($linha, $origem);
            } elseif ($ocupadas > $linha->max_capacity) {
                $this->avisos[] = "Linha {$linha->name}: {$ocupadas} estudantes no UNIBUS 1 e capacidade {$linha->max_capacity} aqui.";
            }

            $this->salvar('Linhas', $linha);
            $mapa[$origem->id] = $linha->id;
        }

        return $mapa;
    }

    /**
     * As linhas de cada instituicao saem de quem usa o transporte hoje.
     *
     * @param  array<int, int>  $linhas
     * @return array<string, int> id da instituicao no UNIBUS 1 => id aqui
     */
    private function importarInstituicoes(array $linhas): array
    {
        $usadas = $this->origem->table('estudantes')
            ->select('instituicao_id', 'line_id')
            ->distinct()
            ->get()
            ->groupBy(fn ($par) => (string) $par->instituicao_id);

        $mapa = [];

        foreach ($this->origem->table('instituicaos')->orderBy('id')->get() as $origem) {
            $instituicao = Instituicao::firstOrNew(['name' => trim($origem->name)]);

            $servidas = collect($usadas->get((string) $origem->id, []))
                ->map(fn ($par) => $linhas[$par->line_id] ?? null)
                ->filter();

            $instituicao->linhas_ids = collect($instituicao->linhas_ids ?? [])
                ->map(fn ($id) => (int) $id)
                ->merge($servidas)
                ->unique()
                ->sort()
                ->values()
                ->all();

            if (! $instituicao->exists) {
                $this->datas($instituicao, $origem);
            }

            $this->salvar('Instituições', $instituicao);
            $mapa[(string) $origem->id] = $instituicao->id;
        }

        return $mapa;
    }

    private function importarCursos(): void
    {
        $nomes = $this->origem->table('estudantes')->pluck('course')
            ->merge($this->origem->table('inscricao_instituicaos')->pluck('course'))
            ->map(fn ($nome) => trim((string) preg_replace('/\s+/u', ' ', (string) $nome)))
            ->filter()
            ->unique(fn ($nome) => mb_strtolower($nome));

        foreach ($nomes as $nome) {
            if (Curso::where('name', $nome)->exists()) {
                $this->contar('Cursos', 'sem_mudanca');

                continue;
            }

            $this->salvar('Cursos', new Curso(['name' => $nome]));
        }
    }

    /**
     * Cada estudante do UNIBUS 1 vira uma inscricao aprovada mais o estudante
     * ligado a ela, como sai da aprovacao feita aqui.
     *
     * @param  array<int, int>  $linhas
     * @param  array<string, int>  $instituicoes
     * @return array<int, Estudante> id do estudante no UNIBUS 1 => estudante aqui
     */
    private function importarEstudantes(array $linhas, array $instituicoes): array
    {
        // O recadastro mais recente de cada estudante decide a situacao.
        $recadastros = $this->origem->table('solicitacaos')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->keyBy('estudante_id');

        $mapa = [];
        $semRecadastro = 0;

        foreach ($this->origem->table('estudantes')->orderBy('id')->get() as $origem) {
            $rotulo = "Estudante #{$origem->id} do UNIBUS 1";
            $cpf = $this->digitos($origem->cpf);
            $email = mb_strtolower(trim((string) $origem->email));
            $instituicaoId = $instituicoes[(string) $origem->instituicao_id] ?? null;

            if (strlen($cpf) !== 11) {
                $this->ignorar('Estudantes', "{$rotulo}: CPF inválido, não importado.");

                continue;
            }

            if ($instituicaoId === null) {
                $this->ignorar('Estudantes', "{$rotulo}: instituição não encontrada, não importado.");

                continue;
            }

            if (Estudante::where('email', $email)->where('cpf', '!=', $cpf)->exists()
                || Inscricao::where('email', $email)->where('cpf', '!=', $cpf)->exists()) {
                $this->ignorar('Estudantes', "{$rotulo}: e-mail já usado por outra pessoa aqui, não importado.");

                continue;
            }

            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->avisos[] = "{$rotulo}: e-mail em formato inválido, importado como está.";
            }

            $recadastro = $recadastros->get($origem->id);
            $semRecadastro += $recadastro ? 0 : 1;
            $dias = $this->dias($origem->days_of_week, $rotulo);
            $telefone = $this->telefone($origem->phone);
            $observacao = $this->texto($origem->observation);

            $inscricao = Inscricao::firstOrNew(['cpf' => $cpf]);
            $inscricao->fill([
                'name' => trim($origem->name),
                'rg' => $this->texto($origem->rg),
                'birth_date' => $origem->birth_date,
                'phone' => $telefone,
                'email' => $email,
                'address' => trim($origem->address),
                'father_name' => $this->texto($origem->father_name),
                'mother_name' => $this->texto($origem->mother_name),
                'status' => 'Aprovado',
                'observation' => $this->notaDeOrigem($origem, $observacao),
                'campos_pendentes' => null,
                'accepted_terms' => (bool) ($recadastro->aceite_veracidade ?? false),
                'accepted_terms_2' => (bool) ($recadastro->aceite_ciencia ?? false),
            ]);
            $this->datas($inscricao, $origem);
            $this->salvar('Inscrições aprovadas', $inscricao);

            $academico = InscricaoInstituicoes::firstOrNew(['inscricao_id' => $inscricao->id]);
            $academico->fill([
                'course' => $this->texto($origem->course),
                'semester' => $this->texto((string) $origem->semester),
                'expected_completion' => $this->conclusao($origem->year_completion),
                'shift' => self::TURNOS[mb_strtolower(trim((string) $origem->periodo))] ?? null,
                'city_destination' => InscricaoInstituicoes::CIDADE_DESTINO,
                'used_transport' => 1,
                'days_of_week' => $dias,
                'has_scholarship' => $origem->has_scholarship ? 1 : 0,
                'scholarship_type' => $this->texto($origem->scholarship_type),
                'instituicao_id' => $instituicaoId,
            ]);
            $this->datas($academico, $origem);
            $this->salvar('Dados acadêmicos', $academico);

            $linhaId = $linhas[$origem->line_id] ?? null;

            if ($linhaId === null) {
                $this->avisos[] = "{$rotulo}: linha do UNIBUS 1 não encontrada, ficou sem linha.";
            }

            if ($observacao !== null && mb_strlen($observacao) > 255) {
                $this->avisos[] = "{$rotulo}: observação maior que 255 caracteres; o texto completo ficou na inscrição.";
            }

            $estudante = Estudante::firstOrNew(['cpf' => $cpf]);
            $estudante->fill([
                'name' => trim($origem->name),
                'email' => $email,
                'birth_date' => $origem->birth_date,
                'phone' => $telefone,
                'address' => trim($origem->address),
                'days_of_week' => $dias,
                'observation' => $observacao === null ? null : Str::limit($observacao, 254, '…'),
                'status' => 'Aprovado',
                // Recadastro rejeitado aqui so tira a situacao (ver SolicitacaoReecadastroService).
                'situacao' => $recadastro && $recadastro->status === 'Rejeitado' ? 'Inativo' : 'Ativo',
                'instituicao_id' => $instituicaoId,
                'linha_id' => $linhaId,
                'inscricao_id' => $inscricao->id,
            ]);
            $this->datas($estudante, $origem);
            $this->salvar('Estudantes', $estudante);

            $mapa[$origem->id] = $estudante;
        }

        if ($semRecadastro > 0) {
            $this->avisos[] = "{$semRecadastro} estudante(s) sem recadastro no UNIBUS 1 vieram como ativos: confira se ainda usam o transporte.";
        }

        return $mapa;
    }

    /**
     * @param  array<int, Estudante>  $estudantes
     */
    private function importarRecadastros(array $estudantes): void
    {
        $solicitacoes = $this->origem->table('solicitacaos')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $periodos = $this->importarPeriodos($solicitacoes->map(fn ($origem) => $this->enviadaEm($origem))->all());
        $porEstudante = [];

        foreach ($solicitacoes as $origem) {
            $estudante = $estudantes[$origem->estudante_id] ?? null;

            if (! $estudante) {
                $this->contar('Recadastros', 'ignorados');

                continue;
            }

            $enviadaEm = $this->enviadaEm($origem);
            $periodo = $periodos[$this->periodoDe($enviadaEm)];
            $status = self::STATUS_RECADASTRO[$origem->status] ?? null;

            if ($status === null) {
                $this->avisos[] = "Recadastro #{$origem->id} do UNIBUS 1: status \"{$origem->status}\" desconhecido, ficou como Pendente.";
                $status = 'Pendente';
            }

            $pendencias = $this->lista($origem->pendencias);
            $campos = array_values(array_intersect($pendencias, SolicitacaoReecadastro::camposCorrigiveis()));

            $solicitacao = SolicitacaoReecadastro::firstOrNew([
                'estudante_id' => $estudante->id,
                'periodo_id' => $periodo->id,
            ]);
            $solicitacao->fill([
                'status' => $status,
                'observacoes' => $this->observacoesDoRecadastro($origem),
                'campos_pendentes' => $campos ?: null,
                'prazo_matricula' => (bool) $origem->prazo_matricula,
                'prazo_cronograma' => (bool) $origem->prazo_cronograma,
                'aceite_veracidade' => (bool) $origem->aceite_veracidade,
                'aceite_ciencia' => (bool) $origem->aceite_ciencia,
                'enviada_em' => $enviadaEm,
                'analisado_em' => in_array($status, ['Aprovado', 'Rejeitado'], true) ? $origem->updated_at : null,
            ]);
            $this->datas($solicitacao, $origem);
            $this->salvar('Recadastros', $solicitacao);

            $porEstudante[$origem->estudante_id][] = [
                'enviada_em' => $enviadaEm,
                'solicitacao' => $solicitacao,
                'periodo' => $periodo,
                'status' => $status,
                'pendencias' => $pendencias,
            ];
        }

        $pasta = rtrim((string) config('services.unibus1.arquivos'), '/');

        if ($pasta === '' || ! is_dir($pasta)) {
            $total = $this->origem->table('documentacaos')->count();
            $this->contagem['Documentos do recadastro'] = ['criados' => 0, 'atualizados' => 0, 'sem_mudanca' => 0, 'ignorados' => $total];
            $this->avisos[] = 'Pasta dos arquivos do UNIBUS 1 não configurada (UNIBUS1_ARQUIVOS): documentos não importados.';

            return;
        }

        foreach ($this->origem->table('documentacaos')->orderBy('id')->get() as $documento) {
            $alvo = $this->recadastroDoDocumento($porEstudante[$documento->estudante_id] ?? [], (string) $documento->created_at);

            if ($alvo === null) {
                $this->contar('Documentos do recadastro', 'ignorados');

                continue;
            }

            $this->importarDocumento($documento, $alvo, $pasta);
        }
    }

    /**
     * Um periodo por semestre em que houve recadastro, fechado: o recadastro do
     * UNIBUS 1 ja aconteceu. Se o periodo ja existe aqui, fica como esta.
     *
     * @param  list<string>  $datas
     * @return array<string, PeriodoReecadastro> "ano-semestre" => periodo
     */
    private function importarPeriodos(array $datas): array
    {
        $limites = [];

        foreach ($datas as $data) {
            $chave = $this->periodoDe($data);
            $dia = Carbon::parse($data)->toDateString();
            $limites[$chave] = [
                min($limites[$chave][0] ?? $dia, $dia),
                max($limites[$chave][1] ?? $dia, $dia),
            ];
        }

        $periodos = [];

        foreach ($limites as $chave => [$inicio, $fim]) {
            [$ano, $semestre] = array_map('intval', explode('-', $chave));
            $periodo = PeriodoReecadastro::firstOrNew(['ano' => $ano, 'semestre' => $semestre]);

            if (! $periodo->exists) {
                $periodo->fill([
                    'data_inicio' => $inicio,
                    'data_fim' => $fim,
                    'status' => 'Fechado',
                    'observacoes' => 'Recadastro feito no UNIBUS 1, trazido pela importação.',
                ]);
            }

            $this->salvar('Períodos de recadastro', $periodo);
            $periodos[$chave] = $periodo;
        }

        return $periodos;
    }

    /**
     * No UNIBUS 1 o documento so aponta para o estudante: vai para o recadastro
     * mais recente enviado ate a data do documento (reenvio de pendencia vem
     * depois do pedido).
     *
     * @param  list<array{enviada_em: string, solicitacao: SolicitacaoReecadastro, periodo: PeriodoReecadastro, status: string, pendencias: list<string>}>  $recadastros
     * @return array{enviada_em: string, solicitacao: SolicitacaoReecadastro, periodo: PeriodoReecadastro, status: string, pendencias: list<string>}|null
     */
    private function recadastroDoDocumento(array $recadastros, string $criadoEm): ?array
    {
        $anteriores = array_filter($recadastros, fn (array $recadastro) => $recadastro['enviada_em'] <= $criadoEm);

        return $anteriores !== [] ? end($anteriores) : ($recadastros[0] ?? null);
    }

    /**
     * @param  array{enviada_em: string, solicitacao: SolicitacaoReecadastro, periodo: PeriodoReecadastro, status: string, pendencias: list<string>}  $alvo
     */
    private function importarDocumento(object $origem, array $alvo, string $pasta): void
    {
        $arquivo = basename((string) $origem->arquivo_path);
        $caminho = $pasta.'/'.ltrim((string) $origem->arquivo_path, '/');

        if (! is_file($caminho)) {
            $this->ignorar('Documentos do recadastro', "Documento #{$origem->id} do UNIBUS 1: arquivo não encontrado, não importado.");

            return;
        }

        // O UNIBUS 1 ja salva o arquivo com o tipo no nome (cronograma_aulas.pdf).
        $tipo = Str::slug(pathinfo($arquivo, PATHINFO_FILENAME), '_') ?: Str::slug((string) $origem->tipo, '_');
        $extensao = strtolower(pathinfo($arquivo, PATHINFO_EXTENSION)) ?: 'pdf';
        $solicitacao = $alvo['solicitacao'];
        $periodo = $alvo['periodo'];
        $destino = "reecadastro/{$periodo->ano}-{$periodo->semestre}/{$solicitacao->estudante_id}/{$tipo}.{$extensao}";

        $documento = DocumentacaoReecadastro::firstOrNew([
            'solicitacao_id' => $solicitacao->id,
            'type' => $tipo,
        ]);
        $documento->fill([
            'estudante_id' => $solicitacao->estudante_id,
            'file_path' => $destino,
            'nome_original' => $arquivo,
            'status' => match ($alvo['status']) {
                'Aprovado' => 'Aprovado',
                'Rejeitado' => 'Rejeitado',
                default => in_array($tipo, $alvo['pendencias'], true) ? 'Rejeitado' : 'Enviado',
            },
        ]);
        $this->datas($documento, $origem);
        $this->salvar('Documentos do recadastro', $documento);

        if ($this->gravar) {
            $this->copiar($caminho, $destino);
        }
    }

    /**
     * So as inscricoes recusadas vem: as em andamento no UNIBUS 1 nao tem os
     * documentos que o fluxo daqui exige.
     *
     * @param  array<string, int>  $instituicoes
     */
    private function importarInscricoesRecusadas(array $instituicoes): void
    {
        $academicos = $this->origem->table('inscricao_instituicaos')->get()->keyBy('id');
        $jaEstudantes = 0;

        foreach ($this->origem->table('inscricaos')->orderBy('id')->get() as $origem) {
            $rotulo = "Inscrição #{$origem->id} do UNIBUS 1";
            $cpf = $this->digitos($origem->cpf);

            if (mb_strtolower(trim((string) $origem->status)) !== 'recusado') {
                $this->ignorar('Inscrições recusadas', "{$rotulo}: ainda em andamento (status \"{$origem->status}\"), não importada.");

                continue;
            }

            if (strlen($cpf) !== 11) {
                $this->ignorar('Inscrições recusadas', "{$rotulo}: CPF inválido, não importada.");

                continue;
            }

            if (Estudante::where('cpf', $cpf)->exists()) {
                $jaEstudantes++;
                $this->contar('Inscrições recusadas', 'ignorados');

                continue;
            }

            $inscricao = Inscricao::firstOrNew(['cpf' => $cpf]);

            if ($inscricao->exists && $inscricao->status !== 'Rejeitado') {
                $this->ignorar('Inscrições recusadas', "{$rotulo}: já há inscrição em andamento aqui com o mesmo CPF, mantida.");

                continue;
            }

            $email = $this->texto(mb_strtolower(trim((string) $origem->email)));

            if ($email !== null && Inscricao::where('email', $email)->where('cpf', '!=', $cpf)->exists()) {
                $this->avisos[] = "{$rotulo}: e-mail já usado em outra inscrição, importada sem e-mail.";
                $email = null;
            }

            $academico = $academicos->get($origem->inscricao_instituicao_id);
            $outra = $this->texto($academico->outra_instituicao ?? null);

            $inscricao->fill([
                'name' => trim($origem->name),
                'rg' => $this->texto($origem->rg),
                'birth_date' => $origem->birth_date,
                'phone' => $this->texto($this->telefone($origem->phone)),
                'email' => $email,
                'cep' => $this->texto($this->digitos($origem->cep)),
                'address' => $this->texto($origem->address),
                'neighborhood' => $this->texto($origem->neighborhood),
                'city' => $this->texto($origem->city),
                'number' => $this->texto($origem->number),
                'father_name' => $this->texto($origem->father_name),
                'mother_name' => $this->texto($origem->mother_name),
                // Mesmo status da rejeicao feita aqui (InscricaoService).
                'status' => 'Rejeitado',
                'observation' => implode("\n", array_filter([
                    $this->texto($origem->motivo_recusa),
                    $outra !== null ? "Instituição informada: {$outra}." : null,
                    "Recusada no UNIBUS 1 (inscrição #{$origem->id}).",
                ])),
            ]);
            $this->datas($inscricao, $origem);
            $this->salvar('Inscrições recusadas', $inscricao);

            $instituicaoId = $academico && $academico->shift !== null
                ? ($instituicoes[(string) $academico->shift] ?? null)
                : null;

            if ($academico === null || $instituicaoId === null) {
                continue;
            }

            $dados = InscricaoInstituicoes::firstOrNew(['inscricao_id' => $inscricao->id]);
            $dados->fill([
                'course' => $this->texto($academico->course),
                'semester' => $this->texto($academico->semester),
                'shift' => self::TURNOS[mb_strtolower(trim((string) $academico->periodo))] ?? null,
                'city_destination' => InscricaoInstituicoes::CIDADE_DESTINO,
                'instituicao_id' => $instituicaoId,
            ]);
            $this->datas($dados, $academico);
            $this->salvar('Dados acadêmicos', $dados);
        }

        if ($jaEstudantes > 0) {
            $this->avisos[] = "{$jaEstudantes} inscrição(ões) recusada(s) não vieram porque o CPF já é de um estudante.";
        }
    }

    private function copiar(string $origem, string $destino): void
    {
        if (Storage::exists($destino) && Storage::size($destino) === filesize($origem)) {
            $this->arquivos['ja_existiam']++;

            return;
        }

        $leitura = fopen($origem, 'rb');

        try {
            Storage::put($destino, $leitura);
        } finally {
            if (is_resource($leitura)) {
                fclose($leitura);
            }
        }

        $this->arquivos['copiados']++;
    }

    private function salvar(string $item, Model $model): void
    {
        $novo = ! $model->exists;

        if (! $novo && ! $model->isDirty()) {
            $this->contar($item, 'sem_mudanca');

            return;
        }

        $model->save();
        $this->contar($item, $novo ? 'criados' : 'atualizados');
    }

    /** Registro novo guarda as datas do UNIBUS 1; os ja importados ficam com as daqui. */
    private function datas(Model $model, object $origem): void
    {
        if ($model->exists) {
            return;
        }

        $criado = $origem->created_at ?? null;
        $model->created_at = $criado ?? now();
        $model->updated_at = $origem->updated_at ?? $criado ?? now();
    }

    private function contar(string $item, string $tipo): void
    {
        $this->contagem[$item] ??= ['criados' => 0, 'atualizados' => 0, 'sem_mudanca' => 0, 'ignorados' => 0];
        $this->contagem[$item][$tipo]++;
    }

    private function ignorar(string $item, string $aviso): void
    {
        $this->contar($item, 'ignorados');
        $this->avisos[] = $aviso;
    }

    private function notaDeOrigem(object $origem, ?string $observacao): string
    {
        $protocolo = trim((string) $origem->port);
        $nota = in_array($protocolo, ['', '-', '0'], true)
            ? "Importado do UNIBUS 1 (estudante #{$origem->id})."
            : "Importado do UNIBUS 1 (estudante #{$origem->id}, protocolo {$protocolo}).";

        // O estudante guarda ate 255 caracteres: o texto inteiro fica aqui.
        if ($observacao !== null && mb_strlen($observacao) > 255) {
            $nota .= "\nObservação completa: {$observacao}";
        }

        return $nota;
    }

    private function observacoesDoRecadastro(object $origem): ?string
    {
        $titularidade = self::TITULARIDADE[$origem->comprovante_titularidade ?? ''] ?? null;

        return $this->texto(implode("\n", array_filter([
            $this->texto($origem->observacao),
            $titularidade !== null ? "Comprovante de residência {$titularidade} (informado no UNIBUS 1)." : null,
        ])));
    }

    private function enviadaEm(object $origem): string
    {
        return (string) ($origem->created_at ?? $origem->updated_at ?? now()->toDateTimeString());
    }

    /**
     * @return list<int>
     */
    private function dias(?string $json, string $rotulo): array
    {
        $dias = [];

        foreach ($this->lista($json) as $nome) {
            $dia = self::DIAS[mb_strtolower(trim((string) $nome))] ?? null;

            if ($dia === null) {
                $this->avisos[] = "{$rotulo}: dia \"{$nome}\" não reconhecido, ignorado.";

                continue;
            }

            $dias[] = $dia;
        }

        $dias = array_values(array_unique($dias));
        sort($dias);

        return $dias;
    }

    /**
     * @return list<string>
     */
    private function lista(?string $json): array
    {
        $valor = json_decode((string) $json, true);

        return is_array($valor) ? array_values(array_map('strval', $valor)) : [];
    }

    private function telefone(?string $telefone): string
    {
        $digitos = $this->digitos($telefone);

        if ($digitos !== '' && ! in_array(strlen($digitos), [10, 11], true)) {
            $this->telefonesForaDoPadrao++;
        }

        return $digitos;
    }

    private function conclusao(?string $ano): ?string
    {
        $ano = trim((string) $ano);

        return preg_match('/^\d{4}$/', $ano) ? "{$ano}-12-31" : null;
    }

    private function periodoDe(string $data): string
    {
        $dia = Carbon::parse($data);

        return $dia->year.'-'.($dia->month <= 6 ? 1 : 2);
    }

    private function digitos(?string $valor): string
    {
        return (string) preg_replace('/\D/', '', (string) $valor);
    }

    private function texto(?string $valor): ?string
    {
        $valor = trim((string) $valor);

        return $valor === '' ? null : $valor;
    }
}
