<?php

namespace App\Services\Inscricao;

use App\Http\Resources\Inscricao\InscricaoResource;
use App\Models\Estudante;
use App\Models\Inscricao;
use App\Models\User;
use App\Services\Estudante\ContaEstudanteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class InscricaoService
{
    public function __construct(
        private readonly InscricaoStatusService $statusService,
        private readonly ContaEstudanteService $contas,
    ) {}

    public function index(): JsonResponse|AnonymousResourceCollection
    {
        try {
            $inscricoes = Inscricao::with([
                'inscricao_instituicao.instituicao',
                'inscricao_documentos',
            ])->get();

            if ($inscricoes->isEmpty()) {
                return response()->json(['message' => 'Nenhuma inscrição cadastrada'], 200);
            }

            return InscricaoResource::collection($inscricoes);
        } catch (Throwable) {
            return response()->json([
                'message' => 'Nenhuma inscrição encontrada',
            ], 404);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function store(array $data): JsonResponse
    {
        try {
            // Credencial devolvida ao estudante: e o que permite consultar e
            // corrigir a propria inscricao depois, ja que ele nao faz login.
            $inscricao = Inscricao::create([...$data, 'access_token' => Str::random(64)]);
            $inscricao = $this->statusService->refreshStatus($inscricao);

            return response()->json(new InscricaoResource($inscricao), 201);
        } catch (Throwable $ex) {
            report($ex);

            return response()->json([
                'message' => 'Falha ao criar inscrição',
            ], 500);
        }
    }

    public function show(string $id): JsonResponse
    {
        try {
            $inscricao = Inscricao::find($id);

            if (! $inscricao) {
                return response()->json(['message' => 'Inscrição não encontrada'], 404);
            }

            return response()->json([
                'data' => new InscricaoResource($inscricao),
                'message' => 'Inscrição encontrada com sucesso',
            ], 200);
        } catch (Throwable $ex) {
            report($ex);

            return response()->json(['message' => 'Erro ao buscar inscrição.',
            ], 500);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(array $data, string $id): JsonResponse
    {
        try {
            $inscricao = Inscricao::find($id);

            if (! $inscricao) {
                return response()->json([
                    'message' => 'Inscrição não encontrada',
                ], 404);
            }

            if ($inscricao->status === 'Em analise') {
                return response()->json([
                    'message' => 'A inscrição já está em análise',
                ], 403);
            }

            if (in_array($inscricao->status, ['Aprovado', 'Rejeitado'], true)) {
                return response()->json([
                    'message' => 'A inscrição já foi analisada',
                ], 403);
            }

            $inscricao->update($data);

            $inscricao = $this->statusService->refreshStatus($inscricao);

            return response()->json([
                'data' => new InscricaoResource($inscricao),
                'message' => 'Inscrição atualizada com sucesso',
            ], 200);
        } catch (Throwable) {
            return response()->json([
                'message' => 'Falha ao atualizar inscrição',
            ], 500);
        }
    }

    public function destroy(string $id): JsonResponse
    {
        try {
            $inscricao = Inscricao::find($id);

            if (! $inscricao) {
                return response()->json(['message' => 'Inscrição não encontrada'], 404);
            }

            $inscricao->delete();

            return response()->json([
                'message' => 'Inscrição deletada com sucesso',
            ], 200);
        } catch (Throwable) {
            return response()->json([
                'message' => 'Falha ao deletar inscrição',
            ], 500);
        }
    }

    /**
     * Registra a decisão da responsável sobre uma inscrição da lista de espera.
     *
     * Aprovar cria (ou atualiza) o estudante correspondente, que passa a estar
     * apto ao benefício, e cria o acesso dele ao portal; recusar guarda o motivo
     * e inativa o estudante caso ele já existisse.
     *
     * @param  array<string, mixed>  $data
     */
    public function analiseInscricao(string $id, array $data, ?User $responsavel = null): JsonResponse
    {
        try {
            $inscricao = Inscricao::with([
                'inscricao_instituicao',
                'inscricao_documentos',
                'estudante',
            ])->find($id);

            if (! $inscricao) {
                return response()->json([
                    'message' => 'Inscrição não encontrada',
                ], 404);
            }

            // Devolver não é recusar: a inscrição volta para o aluno corrigir o que
            // a responsável apontou, mantendo o mesmo CPF e o que já foi preenchido.
            // Rejeitar continua sendo definitivo, para quem não tem direito ao
            // benefício. O status passa a Em revisao, que reabre a edição para o
            // estudante e tira a inscrição da fila de análise até o reenvio.
            if ($data['decisao'] === 'Devolvido') {
                $inscricao->update([
                    'status' => 'Em revisao',
                    'observation' => $data['motivo'],
                    'campos_pendentes' => $data['campos'] ?? [],
                ]);

                // Sem invalidar os documentos apontados, a inscrição voltaria
                // completa para a fila no primeiro salvamento do aluno, sem que
                // ele precisasse reenviar nada.
                $paraReenviar = $data['documentos'] ?? [];

                if ($paraReenviar !== []) {
                    $inscricao->inscricao_documentos()
                        ->whereIn('name', $paraReenviar)
                        ->update(['status' => 'Rejeitado']);
                }

                return response()->json([
                    'message' => 'Inscrição devolvida para correção',
                ], 200);
            }

            if ($data['decisao'] !== 'Aprovado') {
                $inscricao->update([
                    'status' => 'Rejeitado',
                    'observation' => $data['motivo'],
                    // Rejeitar encerra a inscrição: não há mais o que corrigir.
                    'campos_pendentes' => null,
                ]);
                $inscricao->inscricao_documentos()->update(['status' => 'Rejeitado']);

                $inscricao->estudante?->update(['status' => 'Recusado', 'situacao' => 'Inativo']);

                return response()->json([
                    'message' => 'Inscrição rejeitada',
                ], 200);
            }

            if (! $this->statusService->isComplete($inscricao)) {
                return response()->json([
                    'message' => 'A inscrição ainda possui dados ou documentos obrigatórios pendentes.',
                ], 422);
            }

            $dadosInstitucionais = $inscricao->inscricao_instituicao;
            $instituicaoId = $dadosInstitucionais?->instituicao_id;

            // Sem esses dados o estudante não pode ser criado (colunas obrigatórias),
            // e a aprovação seria registrada sem gerar o estudante.
            $faltando = array_keys(array_filter([
                'instituicao' => $instituicaoId === null,
                'data de nascimento' => $inscricao->birth_date === null,
                'telefone' => $inscricao->phone === null,
                'endereço' => $inscricao->address === null,
            ]));

            if ($faltando !== [] && ! $inscricao->estudante) {
                return response()->json([
                    'message' => 'Inscrição incompleta para aprovação. Falta: '.implode(', ', $faltando),
                ], 422);
            }

            $estudante = DB::transaction(function () use ($inscricao, $dadosInstitucionais, $instituicaoId) {
                $inscricao->update([
                    'status' => 'Aprovado',
                    'observation' => null,
                    'campos_pendentes' => null,
                ]);
                $inscricao->inscricao_documentos()->update(['status' => 'Aprovado']);

                $estudanteData = [
                    'name' => $inscricao->name,
                    'email' => $inscricao->email,
                    'cpf' => $inscricao->cpf,
                    'birth_date' => $inscricao->birth_date,
                    'phone' => $inscricao->phone,
                    'address' => $inscricao->address,
                    'days_of_week' => $dadosInstitucionais?->days_of_week ?? [],
                    'observation' => $inscricao->observation,
                    'status' => 'Aprovado',
                    'situacao' => 'Ativo',
                ];

                if ($instituicaoId !== null) {
                    $estudanteData['instituicao_id'] = $instituicaoId;
                }

                if ($inscricao->estudante) {
                    $inscricao->estudante->update($estudanteData);

                    return $inscricao->estudante;
                }

                return Estudante::create([
                    ...$estudanteData,
                    'inscricao_id' => $inscricao->id,
                ]);
            });

            return response()->json([
                'message' => 'Inscrição aprovada'.$this->criarAcesso($responsavel, $estudante),
            ], 200);
        } catch (Throwable $ex) {
            report($ex);

            return response()->json([
                'message' => 'Falha ao registrar decisão',
            ], 500);
        }
    }

    /**
     * Todo estudante aprovado precisa do acesso ao portal. Um problema aqui nao
     * desfaz a aprovacao: a ficha do estudante mostra o botao para tentar de novo.
     */
    private function criarAcesso(?User $responsavel, Estudante $estudante): string
    {
        try {
            $conta = $this->contas->garantir($responsavel, $estudante);
        } catch (Throwable $e) {
            report($e);

            return '. Não foi possível criar o acesso ao portal; tente pela ficha do estudante.';
        }

        if ($conta['motivo'] === ContaEstudanteService::TEM_CONTA) {
            return '.';
        }

        if ($conta['motivo'] !== null) {
            return '. O acesso ao portal não foi criado: '.ContaEstudanteService::MOTIVOS[$conta['motivo']][1];
        }

        return $conta['convite_enviado']
            ? '. Acesso ao portal criado e link para definir a senha enviado ao e-mail do estudante.'
            : '. Acesso ao portal criado, mas o e-mail não saiu: o estudante pode usar "Esqueci minha senha".';
    }
}
