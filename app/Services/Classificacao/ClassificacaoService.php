<?php

namespace App\Services\Classificacao;

use App\Http\Resources\Classificacao\ClassificacaoResource;
use App\Http\Resources\Classificacao\LinhaPublicaResource;
use App\Models\Inscricao;
use App\Models\Linha;
use Illuminate\Http\JsonResponse;

/**
 * Fila publica da lista de espera, por transparencia.
 *
 * Qualquer pessoa, sem login, consulta a ordem de espera de uma linha. A ordem
 * e a data da inscricao — nao ha pontuacao nem criterio de prioridade: quem se
 * inscreveu antes esta na frente.
 */
class ClassificacaoService
{
    /**
     * Status que colocam a inscricao na fila.
     *
     * So entra quem terminou a inscricao e aceitou os dois termos ('Em
     * analise'). 'Incompleto' fica de fora porque a inscricao nasce assim, no
     * primeiro passo do formulario: listar rascunho abandonado empurraria para
     * baixo quem de fato se inscreveu, e exporia em publico o nome de quem
     * desistiu no meio. 'Aprovado' ja recebeu o beneficio e 'Rejeitado' nao
     * disputa mais.
     *
     * Quem foi devolvido para correcao volta a 'Incompleto' e sai da lista ate
     * reenviar — mas nao perde o lugar: a ordem e por `created_at`, que a
     * correcao nao altera.
     *
     * @var list<string>
     */
    private const NA_FILA = ['Em analise'];

    /**
     * Linhas disponiveis para consulta.
     *
     * A tela e publica e `GET /linha` exige permissao, entao a fila traz a sua
     * propria lista de opcoes, reduzida ao que pode ser exibido sem login.
     */
    public function linhas(): JsonResponse
    {
        return response()->json([
            'data' => LinhaPublicaResource::collection(Linha::orderBy('name')->get()),
        ], 200);
    }

    public function index(Linha $linha): JsonResponse
    {
        // A inscricao nao aponta para uma linha: ela aponta para a instituicao,
        // e `instituicoes.linhas_ids` diz quais linhas atendem aquela
        // instituicao. Entao a fila de uma linha e a de quem estuda em alguma
        // instituicao por ela atendida — e quem estuda numa instituicao servida
        // por duas linhas aparece nas duas filas, porque a linha dele so sera
        // definida quando a responsavel o aprovar.
        $fila = Inscricao::query()
            ->whereIn('status', self::NA_FILA)
            ->whereHas(
                'inscricao_instituicao.instituicao',
                fn ($query) => $query->whereJsonContains('linhas_ids', $linha->id),
            )
            // O id desempata inscricoes gravadas no mesmo segundo, para a
            // posicao nao mudar de uma consulta para a outra.
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->values()
            ->map(function (Inscricao $inscricao, int $indice) {
                $inscricao->posicao = $indice + 1;

                return $inscricao;
            });

        return response()->json([
            'data' => [
                'linha' => new LinhaPublicaResource($linha),
                'classificacao' => ClassificacaoResource::collection($fila),
                'total' => $fila->count(),
            ],
        ], 200);
    }
}
