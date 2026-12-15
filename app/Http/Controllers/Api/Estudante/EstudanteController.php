<?php

namespace App\Http\Controllers\Api\Estudante;

use App\Http\Controllers\Controller;
use App\Http\Requests\Estudante\StoreEstudanteRequest;
use App\Http\Requests\Estudante\UpdateEstudanteRequest;
use App\Services\Estudante\EstudanteService;
use Illuminate\Http\Request;

/**
 * @group Estudantes
 *
 * Rotas para cadastrar, consultar, atualizar, remover e contar estudantes.
 *
 * @authenticated
 */
class EstudanteController extends Controller
{
    public function __construct(private readonly EstudanteService $estudanteService) {}

    /**
     * Listar estudantes.
     *
     * Retorna a lista paginada de estudantes cadastrados.
     */
    public function index(Request $request)
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->estudanteService->index(
            (int) $request->query('per_page', 10),
            trim($validated['search'] ?? ''),
            trim($validated['q'] ?? ''),
        );
    }

    /**
     * Cadastrar estudante.
     *
     * Cria um estudante e define o status inicial como "Lista de espera" e a situação como "Inativo".
     */
    public function store(StoreEstudanteRequest $request)
    {
        return $this->estudanteService->store($request->validated());
    }

    /**
     * Exibir estudante.
     *
     * Retorna os dados de um estudante especifico.
     *
     * @urlParam estudante integer required ID do estudante. Example: 1
     */
    public function show(string $id)
    {
        return $this->estudanteService->show($id);
    }

    /**
     * Atualizar estudante.
     *
     * Atualiza os dados de um estudante existente.
     *
     * @urlParam estudante integer required ID do estudante. Example: 1
     */
    public function update(UpdateEstudanteRequest $request, string $id)
    {
        return $this->estudanteService->update($request->validated(), $id);
    }

    /**
     * Remover estudante.
     *
     * Remove um estudante do cadastro.
     *
     * @urlParam estudante integer required ID do estudante. Example: 1
     */
    public function destroy(Request $request, string $id)
    {
        return $this->estudanteService->destroy($request->user(), $id);
    }

    /**
     * Contar estudantes.
     *
     * Retorna o total de estudantes cadastrados.
     */
    public function countEstudantes()
    {
        return $this->estudanteService->countEstudantes();
    }

    /**
     * Listar estudantes ativos.
     *
     * Retorna estudantes com situação Ativo.
     */
    public function estudantesAtivos()
    {
        return $this->estudanteService->estudantesAtivos();
    }

    /**
     * Exportar estudantes.
     *
     * Retorna documento EXCEL/PDF/CSV.
     */
    public function exportarEstudantes(string $type)
    {
        return $this->estudanteService->exportarEstudantes($type);
    }
}
