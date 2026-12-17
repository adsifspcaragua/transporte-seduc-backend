<?php

namespace App\Services\Reecadastro;

use App\Models\Estudante;
use App\Models\PeriodoReecadastro;
use App\Models\SolicitacaoReecadastro;
use App\Support\HorarioLocal;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Quem esta ativo e nao concluiu o recadastro do periodo.
 *
 * A solicitacao so nasce quando o estudante acessa pelo CPF, entao quem nunca
 * entrou nao gera registro nenhum e some da tela de solicitacoes. Sem esta
 * consulta a responsavel nao tem como saber quem faltou.
 *
 * Quem nao conclui fica inativo (ao fechar o periodo, ou quando vence o prazo
 * extra do cronograma) ate concluir: ele ainda envia o recadastro atrasado e
 * volta a ativo quando a responsavel aprova.
 */
class AusentesReecadastroService
{
    public function index(string $periodoId): JsonResponse
    {
        $periodo = PeriodoReecadastro::find($periodoId);

        if (! $periodo) {
            return response()->json(['message' => 'Período de recadastro não encontrado'], 404);
        }

        return response()->json([
            'data' => $this->ausentes($periodo)->map(fn (Estudante $estudante) => [
                'id' => $estudante->id,
                'name' => $estudante->name,
                'cpf' => $estudante->cpf,
                'email' => $estudante->email,
                'phone' => $estudante->phone,
                'situacao' => $this->situacao($estudante, $periodo),
            ])->values(),
            'periodo' => [
                'id' => $periodo->id,
                'referencia' => $periodo->referencia,
                'status' => $periodo->status,
            ],
        ]);
    }

    /**
     * Inativa apenas os estudantes indicados, e apenas se de fato estiverem
     * ausentes: assim um id solto no payload nao derruba quem ja recadastrou.
     */
    public function inativar(string $periodoId, array $estudanteIds): JsonResponse
    {
        $periodo = PeriodoReecadastro::find($periodoId);

        if (! $periodo) {
            return response()->json(['message' => 'Período de recadastro não encontrado'], 404);
        }

        $ausentes = $this->ausentes($periodo)->pluck('id');
        $alvos = $ausentes->intersect($estudanteIds)->values();
        $ignorados = collect($estudanteIds)->diff($ausentes)->values();

        if ($alvos->isEmpty()) {
            return response()->json([
                'message' => 'Nenhum dos estudantes informados está sem recadastro neste período.',
                'ignorados' => $ignorados,
            ], 422);
        }

        DB::transaction(function () use ($alvos, $periodo) {
            Estudante::whereIn('id', $alvos)->update([
                'situacao' => 'Inativo',
                'recadastro_pendente_id' => $periodo->id,
            ]);
        });

        return response()->json([
            'message' => "{$alvos->count()} estudante(s) inativado(s) por falta de recadastro.",
            'inativados' => $alvos,
            'ignorados' => $ignorados,
        ]);
    }

    /**
     * Fechar o periodo inativa todos os que nao concluiram o recadastro.
     * Devolve quantos foram inativados.
     */
    public function inativarAoFechar(PeriodoReecadastro $periodo): int
    {
        return Estudante::semRecadastro($periodo)->update([
            'situacao' => 'Inativo',
            'recadastro_pendente_id' => $periodo->id,
        ]);
    }

    /**
     * Quem mandou o recadastro sem o cronograma e deixou o prazo extra vencer
     * fica inativo, como quem nao concluiu. Cada recadastro e tratado uma vez
     * so: se a responsavel reativar o estudante, ele nao volta a cair.
     * Devolve quantos foram inativados.
     */
    public function inativarCronogramaVencido(): int
    {
        $hoje = HorarioLocal::hoje()->toDateString();
        $inativados = 0;

        SolicitacaoReecadastro::with(['documentos', 'periodo', 'estudante'])
            ->where('prazo_cronograma', true)
            ->whereNull('cronograma_vencido_em')
            ->whereNotIn('status', ['Pendente', 'Rejeitado'])
            ->whereHas('periodo', fn ($query) => $query->where('status', 'Fechado'))
            ->get()
            ->filter(fn (SolicitacaoReecadastro $solicitacao) => $solicitacao->aguardaCronograma()
                && $solicitacao->periodo->prazoCronogramaAte()?->toDateString() < $hoje)
            ->each(function (SolicitacaoReecadastro $solicitacao) use (&$inativados) {
                DB::transaction(function () use ($solicitacao, &$inativados) {
                    $solicitacao->update(['cronograma_vencido_em' => now()]);

                    if ($solicitacao->estudante?->situacao === 'Ativo') {
                        $solicitacao->estudante->update([
                            'situacao' => 'Inativo',
                            'recadastro_pendente_id' => $solicitacao->periodo_id,
                        ]);
                        $inativados++;
                    }
                });
            });

        return $inativados;
    }

    /**
     * Ativos que nao tem recadastro aprovado nem em analise no periodo.
     *
     * @return Collection<int, Estudante>
     */
    private function ausentes(PeriodoReecadastro $periodo)
    {
        return Estudante::semRecadastro($periodo)->orderBy('name')->get();
    }

    /**
     * Diz em que pe o estudante parou, para a responsavel decidir com contexto.
     */
    private function situacao(Estudante $estudante, PeriodoReecadastro $periodo): string
    {
        $solicitacao = SolicitacaoReecadastro::where('periodo_id', $periodo->id)
            ->where('estudante_id', $estudante->id)
            ->first();

        return match ($solicitacao?->status) {
            null => 'Não iniciou',
            'Pendente' => 'Começou e não enviou',
            'Pendencia' => 'Devolvido e não corrigiu',
            'Rejeitado' => 'Rejeitado',
            default => $solicitacao->status,
        };
    }
}
