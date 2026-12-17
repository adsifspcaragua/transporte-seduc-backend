<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Linha;
use App\Services\Classificacao\ClassificacaoService;
use Illuminate\Http\JsonResponse;

/**
 * @group Classificacao da lista de espera
 *
 * Consulta publica, sem login, da ordem de espera de cada linha.
 */
class ClassificacaoController extends Controller
{
    public function __construct(private readonly ClassificacaoService $classificacaoService) {}

    /**
     * Listar linhas para consulta.
     *
     * Retorna as linhas que podem ter a fila consultada publicamente.
     */
    public function linhas(): JsonResponse
    {
        return $this->classificacaoService->linhas();
    }

    /**
     * Consultar a fila de uma linha.
     *
     * Retorna a lista de espera da linha, em ordem de inscricao, com a posicao
     * de cada estudante.
     *
     * @urlParam linha integer required ID da linha. Example: 1
     */
    public function index(Linha $linha): JsonResponse
    {
        return $this->classificacaoService->index($linha);
    }
}
