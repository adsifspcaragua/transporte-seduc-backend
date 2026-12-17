<?php

namespace App\Services\Estudante;

use App\Exports\EstudantesExport;
use App\Http\Resources\Estudante\EstudanteResource;
use App\Models\Estudante;
use App\Models\Frequencia;
use App\Models\User;
use App\Services\Auditoria\AuditoriaService;
use Barryvdh\DomPDF\Facade\Pdf;
use Dompdf\Dompdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;

class EstudanteService
{
    public function __construct(private readonly AuditoriaService $auditoria) {}

    public function index(int $perPage = 10, string $search = '', string $generalSearch = ''): JsonResponse|AnonymousResourceCollection
    {
        $allowedPerPage = [10, 15, 20, 30];
        $perPage = in_array($perPage, $allowedPerPage, true) ? $perPage : 10;

        $estudantes = Estudante::with(['inscricao.inscricao_instituicao', 'inscricao.inscricao_documentos', 'recadastroPendente'])
            ->when($search !== '', fn ($query) => $query->where('name', 'like', '%'.addcslashes($search, '%_\\').'%'))
            ->when($generalSearch !== '', function ($query) use ($generalSearch) {
                $term = '%'.addcslashes($generalSearch, '%_\\').'%';
                $query->where(function ($query) use ($term) {
                    $query->where('name', 'like', $term)
                        ->orWhere('email', 'like', $term)
                        ->orWhere('status', 'like', $term)
                        ->orWhere('situacao', 'like', $term)
                        ->orWhereRelation('linha', 'name', 'like', $term)
                        ->orWhereRelation('instituicao', 'name', 'like', $term)
                        ->orWhereHas('inscricao.inscricao_instituicao', fn ($dados) => $dados->where('course', 'like', $term)
                            ->orWhere('semester', 'like', $term)
                            ->orWhereRelation('instituicao', 'name', 'like', $term))
                        ->orWhere(fn ($q) => $q->whereNull('name')->whereRelation('inscricao', 'name', 'like', $term))
                        ->orWhere(fn ($q) => $q->whereNull('email')->whereRelation('inscricao', 'email', 'like', $term));
                });
            })
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();

        if ($estudantes->isEmpty() && $search === '' && $generalSearch === '') {
            return response()->json(['message' => 'Nenhum estudante cadastrado'], 200);
        }

        return EstudanteResource::collection($estudantes);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function store(array $data): JsonResponse
    {
        try {
            $estudante = DB::transaction(function () use ($data) {
                $data['status'] = 'Lista de espera';
                $data['situacao'] = 'Inativo';

                return Estudante::create($data);
            });

            return response()->json([
                'data' => new EstudanteResource($estudante),
                'message' => 'Estudante criado com sucesso',
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Erro ao cadastrar estudante',
            ], 500);
        }
    }

    public function show(string $id): JsonResponse
    {
        try {
            $estudante = Estudante::with(['inscricao.inscricao_instituicao', 'inscricao.inscricao_documentos', 'recadastroPendente'])->find($id);

            if (! $estudante) {
                return response()->json(['message' => 'Estudante não encontrado'], 404);
            }

            return response()->json([
                'data' => new EstudanteResource($estudante),
                'message' => 'Estudante encontrado com sucesso',
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Erro ao encontrar estudante',
            ], 500);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(array $data, string $id): JsonResponse
    {
        try {
            $estudante = DB::transaction(function () use ($data, $id) {
                $estudante = Estudante::with(['inscricao.inscricao_instituicao', 'inscricao.inscricao_documentos', 'recadastroPendente'])->find($id);

                if (! $estudante) {
                    return null;
                }

                $estudanteData = array_intersect_key($data, array_flip([
                    'name',
                    'email',
                    'cpf',
                    'birth_date',
                    'phone',
                    'address',
                    'observation',
                    'status',
                    'situacao',
                    'linha_id',
                    'user_id',
                    'instituicao_id',
                    'inscricao_id',
                ]));

                // Ativado a mao pela responsavel: ja nao deve o recadastro.
                if (($estudanteData['situacao'] ?? null) === 'Ativo') {
                    $estudanteData['recadastro_pendente_id'] = null;
                }

                $inscricaoData = array_intersect_key($data, array_flip([
                    'name',
                    'cpf',
                    'rg',
                    'birth_date',
                    'phone',
                    'email',
                    'cep',
                    'address',
                    'neighborhood',
                    'city',
                    'complement',
                    'number',
                    'father_name',
                    'mother_name',
                    'observation',
                ]));

                $instituicaoData = array_intersect_key($data, array_flip([
                    'course',
                    'semester',
                    'expected_completion',
                    'shift',
                    'city_destination',
                    'used_transport',
                    'days_of_week',
                    'has_scholarship',
                    'scholarship_type',
                    'instituicao_id',
                ]));

                if ($estudanteData !== []) {
                    $estudante->update($estudanteData);
                }

                if ($inscricaoData !== [] && $estudante->inscricao) {
                    $estudante->inscricao->update($inscricaoData);
                }

                if ($instituicaoData !== [] && $estudante->inscricao) {
                    $estudante->inscricao->inscricao_instituicao()->updateOrCreate(
                        ['inscricao_id' => $estudante->inscricao->id],
                        $instituicaoData,
                    );
                }

                return $estudante->refresh()->load('inscricao.inscricao_instituicao');
            });

            if (! $estudante) {
                return response()->json(['message' => 'Estudante não encontrado'], 404);
            }

            return response()->json([
                'data' => new EstudanteResource($estudante),
                'message' => 'Estudante atualizado com sucesso',
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Erro ao atualizar estudante',
            ], 500);
        }
    }

    public function destroy(?User $user, string $id): JsonResponse
    {
        try {
            $estudante = Estudante::find($id);

            if (! $estudante) {
                return response()->json(['message' => 'Estudante não encontrado'], 404);
            }

            // Presenca e frequencia sao historico: o caminho para quem saiu do
            // transporte e inativar, nao apagar. Uma linha "Pendente" na chamada
            // aberta ainda nao diz nada sobre o estudante, entao nao conta.
            $presencas = $estudante->presencas()->count();
            $frequencias = $estudante->frequencias()->where('situacao', '!=', Frequencia::PENDENTE)->count();

            if ($presencas > 0 || $frequencias > 0) {
                return response()->json([
                    'message' => "Este estudante tem histórico registrado ({$presencas} presença(s) e {$frequencias} marcação(ões) de frequência). Inative-o em vez de excluir.",
                ], 409);
            }

            $estudanteExibir = $estudante;
            $removidos = [
                'dispositivos_removidos' => $estudante->dispositivos()->count(),
                'solicitacoes_removidas' => $estudante->solicitacoesDispositivo()->count(),
            ];
            DB::transaction(function () use ($estudante) {
                $estudante->frequencias()->where('situacao', Frequencia::PENDENTE)->delete();
                $estudante->delete();
            });
            $this->auditoria->registrar($user, 'estudante.excluir', null, ['estudante_id' => (int) $id, ...$removidos]);

            return response()->json([
                'data' => new EstudanteResource($estudanteExibir),
                'message' => 'Estudante deletado com sucesso',
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Erro ao excluir estudante',
            ], 500);
        }
    }

    public function countEstudantes(): JsonResponse
    {
        try {
            return response()->json([
                'data' => Estudante::count(),
                'message' => 'Contagem de estudantes realizada com sucesso',
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Erro ao contar estudantes',
            ], 500);
        }
    }

    public function estudantesAtivos(): JsonResponse
    {
        try {
            $estudantes = Estudante::where('situacao', 'Ativo')->paginate(10);

            return response()->json([
                'data' => EstudanteResource::collection($estudantes),
                'message' => 'Estudantes ativos retornados com sucesso',
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Erro ao retornar estudantes ativos',
            ], 500);
        }
    }

    public function exportarEstudantes(string $type)
    {
        try {
            if (! in_array($type, ['csv', 'pdf', 'xlsx'], true)) {
                return response()->json([
                    'message' => 'Tipo de arquivo inválido. Use csv, pdf ou xlsx.',
                ], 400);
            }

            $export = new EstudantesExport(
                Estudante::with(['instituicao', 'linha', 'inscricao.inscricao_instituicao'])
                    ->orderBy('name')
                    ->get(),
            );
            $geradoEm = now('America/Sao_Paulo');
            $arquivo = 'estudantes-'.$geradoEm->format('Y-m-d').'.'.$type;

            if ($type === 'pdf') {
                $pdf = Pdf::loadView('exports.estudantes', [
                    'estudantes' => $export->linhas(),
                    'resumo' => $export->resumo(),
                    'geradoEm' => $geradoEm,
                ])->setPaper('a4', 'landscape');

                $pdf->render();
                $this->numerarPaginas($pdf->getDomPDF());

                return $pdf->download($arquivo);
            }

            return Excel::download(
                $export,
                $arquivo,
                $type === 'csv' ? \Maatwebsite\Excel\Excel::CSV : \Maatwebsite\Excel\Excel::XLSX,
            );
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Erro ao exportar lista de estudantes',
            ], 500);
        }
    }

    /**
     * O total de páginas só existe depois da renderização, por isso o
     * "Página X de Y" é escrito no canvas e não no HTML.
     */
    private function numerarPaginas(Dompdf $dompdf): void
    {
        $canvas = $dompdf->getCanvas();
        $fonte = $dompdf->getFontMetrics()->getFont('Helvetica');
        $tamanho = 6;
        $texto = 'Página {PAGE_NUM} de {PAGE_COUNT}';
        $largura = $dompdf->getFontMetrics()->getTextWidth('Página 0 de 0', $fonte, $tamanho);

        $canvas->page_text(
            $canvas->get_width() - 24 - $largura,
            $canvas->get_height() - 30,
            $texto,
            $fonte,
            $tamanho,
            [0.392, 0.455, 0.545],
        );
    }
}
