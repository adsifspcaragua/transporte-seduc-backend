<?php

namespace App\Services\Reecadastro;

use App\Http\Requests\Reecadastro\Publico\EnviarDocumentoRequest;
use App\Http\Resources\Reecadastro\Publico\SituacaoResource;
use App\Models\DocumentacaoReecadastro;
use App\Models\Estudante;
use App\Models\PeriodoReecadastro;
use App\Models\SolicitacaoReecadastro;
use App\Services\Estudante\CodigoAcessoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Fluxo do estudante, sem login: ele informa o CPF, confirma o código recebido
 * por e-mail e, se o recadastro estiver aberto, envia os documentos do período.
 *
 * A consulta devolve um token de curta duração que autoriza os envios
 * seguintes, para que o ID da solicitação sozinho não dê acesso aos dados.
 */
class ReecadastroPublicoService
{
    /** Validade do token da sessão pública, em horas. */
    private const TOKEN_HORAS = 2;

    public function __construct(private readonly CodigoAcessoService $codigos) {}

    /**
     * Primeira etapa: confere se há o que recadastrar e envia o código ao e-mail
     * do cadastro. A situação do estudante só aparece depois do código.
     */
    public function solicitarCodigo(string $cpf): JsonResponse
    {
        $estudante = Estudante::where('cpf', $cpf)->first();

        if (! PeriodoReecadastro::aberto()
            && ! ($estudante && SolicitacaoReecadastro::podeEntrarComPeriodoFechado($estudante))
        ) {
            return response()->json([
                'message' => 'O período de recadastro está fechado no momento.',
            ], 409);
        }

        if (! $estudante) {
            return response()->json([
                'message' => 'CPF não encontrado. Somente estudantes já cadastrados no transporte podem recadastrar.',
            ], 404);
        }

        return $this->codigos->solicitar($cpf);
    }

    /**
     * Com o código certo, consulta a situação do estudante e abre a solicitação
     * do período corrente quando ainda não existir.
     */
    public function consulta(string $cpf, string $codigo): JsonResponse
    {
        if (! $this->codigos->confirmar($cpf, $codigo)) {
            return $this->codigos->recusa();
        }

        try {
            $periodo = PeriodoReecadastro::aberto();
            $estudante = Estudante::where('cpf', $cpf)->first();

            if (! $periodo && ! ($estudante && SolicitacaoReecadastro::podeEntrarComPeriodoFechado($estudante))) {
                return response()->json([
                    'message' => 'O período de recadastro está fechado no momento.',
                ], 409);
            }

            if (! $estudante) {
                return response()->json([
                    'message' => 'CPF não encontrado. Somente estudantes já cadastrados no transporte podem recadastrar.',
                ], 404);
            }

            // Inativo so entra se a inativacao foi por nao concluir o
            // recadastro: concluindo, volta a ativo.
            if (! $estudante->podeRecadastrar()) {
                return response()->json([
                    'message' => 'Seu cadastro não está ativo. Procure a responsável pelo transporte universitário.',
                ], 403);
            }

            // Periodo fechado: so chega aqui quem deve o recadastro ou ainda
            // pode mandar o cronograma no prazo extra.
            $solicitacao = SolicitacaoReecadastro::paraEstudante($estudante, $periodo);

            $solicitacao->update([
                'access_token' => Str::random(64),
                'token_expira_em' => now()->addHours(self::TOKEN_HORAS),
            ]);

            $solicitacao->load(['documentos', 'estudante', 'periodo']);

            return response()->json([
                'data' => new SituacaoResource($solicitacao),
                'message' => $this->mensagemSituacao($solicitacao),
            ], 200);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Erro ao consultar o recadastro',
            ], 500);
        }
    }

    /**
     * Envia (ou reenvia) um dos documentos exigidos no período.
     */
    public function enviarDocumento(EnviarDocumentoRequest $request, string $id): JsonResponse
    {
        try {
            $data = $request->validated();
            $solicitacao = SolicitacaoReecadastro::with(['documentos', 'estudante', 'periodo'])->find($id);

            // O cronograma de quem pediu o prazo extra entra mesmo depois do
            // envio do recadastro e do fechamento do periodo; o resto, nao.
            $cronogramaNoPrazoExtra = $solicitacao
                && $data['type'] === 'cronograma_aulas'
                && $solicitacao->recebeCronogramaNoPrazoExtra();

            $erro = $cronogramaNoPrazoExtra
                ? $this->recusarToken($solicitacao, $data['token'])
                : $this->recusarEnvio($solicitacao, $data['token']);

            if ($erro) {
                return $erro;
            }

            if (! $cronogramaNoPrazoExtra
                && $solicitacao->status === 'Pendencia'
                && ! $this->pendente($solicitacao, $data['type'])
            ) {
                return response()->json([
                    'message' => 'Este documento já foi aceito. Reenvie apenas os documentos devolvidos pela análise.',
                ], 403);
            }

            $arquivo = $request->file('arquivo');
            $pasta = 'reecadastro/'.$solicitacao->periodo->ano.'-'.$solicitacao->periodo->semestre.'/'.$solicitacao->estudante_id;
            $caminho = $arquivo->storeAs($pasta, $data['type'].'.'.$arquivo->getClientOriginalExtension());

            $anterior = $solicitacao->documentos->firstWhere('type', $data['type']);

            if ($anterior && $anterior->file_path && $anterior->file_path !== $caminho) {
                Storage::delete($anterior->file_path);
            }

            DocumentacaoReecadastro::updateOrCreate(
                ['solicitacao_id' => $solicitacao->id, 'type' => $data['type']],
                [
                    'estudante_id' => $solicitacao->estudante_id,
                    'file_path' => $caminho,
                    'nome_original' => $arquivo->getClientOriginalName(),
                    'status' => 'Enviado',
                    'observacoes' => null,
                ],
            );

            // Cronograma atrasado de quem ja tinha o recadastro aprovado: volta
            // para a fila da responsavel, que aprova e reativa o estudante.
            if ($cronogramaNoPrazoExtra && $solicitacao->atrasada() && $solicitacao->status === 'Aprovado') {
                $solicitacao->update(['status' => 'Em analise']);
            }

            $solicitacao->load('documentos');

            return response()->json([
                'data' => new SituacaoResource($solicitacao),
                'message' => 'Documento enviado com sucesso.',
            ], 200);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Erro ao enviar documento de recadastro',
            ], 500);
        }
    }

    /**
     * Encerra o envio: valida os documentos exigidos (considerando os pedidos
     * de prazo adicional) e coloca a solicitação em análise.
     *
     * @param  array<string, mixed>  $data
     */
    public function atualizarDados(array $data, string $id): JsonResponse
    {
        try {
            $solicitacao = SolicitacaoReecadastro::with([
                'documentos',
                'estudante.inscricao.inscricao_instituicao',
                'periodo',
            ])->find($id);

            if ($erro = $this->recusarEnvio($solicitacao, $data['token'])) {
                return $erro;
            }

            $inscricao = $solicitacao->estudante?->inscricao;

            if (! $inscricao) {
                return response()->json([
                    'message' => 'O cadastro original do estudante não foi encontrado.',
                ], 409);
            }

            $pessoais = collect($data)->only([
                'name', 'rg', 'father_name', 'mother_name', 'birth_date', 'phone',
                'email', 'cep', 'address', 'neighborhood', 'complement', 'city', 'number',
            ])->all();
            $institucionais = collect($data)->only([
                'course', 'semester', 'expected_completion', 'instituicao_id', 'shift',
                'city_destination', 'used_transport', 'days_of_week', 'has_scholarship',
                'scholarship_type',
            ])->all();

            DB::transaction(function () use ($solicitacao, $inscricao, $pessoais, $institucionais) {
                $inscricao->update($pessoais);
                $inscricao->inscricao_instituicao()->updateOrCreate(
                    ['inscricao_id' => $inscricao->id],
                    $institucionais,
                );
                $solicitacao->estudante->update([
                    'name' => $pessoais['name'],
                    'email' => $pessoais['email'],
                    'birth_date' => $pessoais['birth_date'],
                    'phone' => $pessoais['phone'],
                    'address' => $pessoais['address'],
                    'days_of_week' => $institucionais['days_of_week'],
                    'instituicao_id' => $institucionais['instituicao_id'],
                ]);
            });

            $solicitacao->load([
                'documentos',
                'estudante.inscricao.inscricao_instituicao',
                'periodo',
            ]);

            return response()->json([
                'data' => new SituacaoResource($solicitacao),
                'message' => 'Dados cadastrais atualizados com sucesso.',
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'Erro ao atualizar os dados cadastrais.'], 500);
        }
    }

    public function finalizar(array $data, string $id): JsonResponse
    {
        try {
            $solicitacao = SolicitacaoReecadastro::with(['documentos', 'estudante', 'periodo'])->find($id);

            if ($erro = $this->recusarEnvio($solicitacao, $data['token'])) {
                return $erro;
            }

            $prazos = [
                'declaracao_matricula' => ! $data['possui_matricula'],
                'cronograma_aulas' => ! $data['possui_cronograma'],
            ];

            $faltando = [];

            foreach (DocumentacaoReecadastro::TIPOS as $tipo => $label) {
                if ($prazos[$tipo] ?? false) {
                    continue;
                }

                $documento = $solicitacao->documentos->firstWhere('type', $tipo);

                if (! $documento || $documento->status === 'Rejeitado') {
                    $faltando[] = $label;
                }
            }

            if ($faltando !== []) {
                return response()->json([
                    'message' => 'Envie todos os documentos antes de finalizar. Falta: '.implode(', ', $faltando),
                ], 422);
            }

            $solicitacao->update([
                'status' => 'Em analise',
                'prazo_matricula' => $prazos['declaracao_matricula'],
                'prazo_cronograma' => $prazos['cronograma_aulas'],
                'aceite_veracidade' => true,
                'aceite_ciencia' => true,
                'enviada_em' => now(),
                // Reenviar encerra a pendencia: sem limpar, o estudante seguiria
                // vendo "corrija estes campos" depois de ja ter corrigido.
                'observacoes' => null,
                'campos_pendentes' => null,
                'access_token' => null,
                'token_expira_em' => null,
            ]);

            $solicitacao->refresh()->load(['documentos', 'periodo']);
            $prazoCronograma = $solicitacao->aguardaCronograma()
                ? $solicitacao->periodo->prazoCronogramaAte()
                : null;

            return response()->json([
                'data' => new SituacaoResource($solicitacao),
                'message' => 'Recadastro enviado. Seus dados estão em análise.'
                    .($solicitacao->atrasada()
                        ? ' O transporte volta quando a responsável aprovar.'
                        : '')
                    .($prazoCronograma && ! $solicitacao->atrasada()
                        ? ' Envie o cronograma de aulas até '.$prazoCronograma->format('d/m/Y').'.'
                        : ''),
            ], 200);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Erro ao finalizar o recadastro',
            ], 500);
        }
    }

    /**
     * Verifica solicitação, token e situação antes de aceitar qualquer envio.
     * Devolve a resposta de erro correspondente ou null quando está tudo certo.
     */
    private function recusarEnvio(?SolicitacaoReecadastro $solicitacao, string $token): ?JsonResponse
    {
        if ($erro = $this->recusarToken($solicitacao, $token)) {
            return $erro;
        }

        // Fechado o periodo, so quem deve o recadastro ainda envia.
        if ($solicitacao->periodo->status !== 'Aberto' && ! $solicitacao->atrasada()) {
            return response()->json([
                'message' => 'O período de recadastro está fechado no momento.',
            ], 409);
        }

        if (! $solicitacao->aceitaEnvio()) {
            return response()->json([
                'message' => $solicitacao->finalizada()
                    ? 'Este recadastro já foi analisado.'
                    : 'Seus dados já foram enviados e estão em análise.',
            ], 409);
        }

        return null;
    }

    /** Solicitação existente e token da sessão pública válido. */
    private function recusarToken(?SolicitacaoReecadastro $solicitacao, string $token): ?JsonResponse
    {
        if (! $solicitacao) {
            return response()->json(['message' => 'Solicitação de recadastro não encontrada'], 404);
        }

        if (! $solicitacao->access_token
            || ! hash_equals($solicitacao->access_token, $token)
            || ! $solicitacao->token_expira_em
            || $solicitacao->token_expira_em->isPast()
        ) {
            return response()->json([
                'message' => 'Sessão expirada. Informe o CPF novamente para continuar.',
            ], 401);
        }

        return null;
    }

    /** O documento foi devolvido pela análise (ou nunca foi enviado). */
    private function pendente(SolicitacaoReecadastro $solicitacao, string $tipo): bool
    {
        $documento = $solicitacao->documentos->firstWhere('type', $tipo);

        return ! $documento || $documento->status === 'Rejeitado';
    }

    private function mensagemSituacao(SolicitacaoReecadastro $solicitacao): string
    {
        if ($solicitacao->atrasada() && $solicitacao->aceitaEnvio()) {
            return 'Seu cadastro está inativo porque o recadastro não foi concluído. Envie agora: o transporte volta quando a responsável aprovar.';
        }

        return match ($solicitacao->status) {
            'Em analise' => 'Seus dados já foram enviados e estão em análise.',
            'Pendencia' => 'A análise devolveu documentos para reenvio.',
            'Aprovado' => 'Seu recadastro foi aprovado.',
            'Rejeitado' => 'Seu recadastro foi rejeitado.',
            default => 'Recadastro liberado para o envio dos documentos.',
        };
    }
}
