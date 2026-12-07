<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\AtivarMfaRequest;
use App\Http\Requests\Auth\CodigoRequest;
use App\Http\Requests\Auth\SenhaAtualRequest;
use App\Services\Auth\VerificacaoDuasEtapasService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Autenticacao
 *
 * Verificacao em duas etapas da propria conta: com ela ligada, o login pede
 * tambem um codigo enviado por e-mail ou SMS.
 */
class VerificacaoDuasEtapasController extends Controller
{
    public function __construct(private readonly VerificacaoDuasEtapasService $service) {}

    /**
     * Situacao da verificacao em duas etapas.
     *
     * Se esta ligada, por qual canal, e o e-mail e o celular (mascarados) que
     * podem receber codigos.
     */
    public function estado(Request $request): JsonResponse
    {
        return $this->service->estado($request->user());
    }

    /**
     * Ativar: enviar codigo.
     *
     * Confere a senha e envia um codigo ao canal escolhido. A verificacao so
     * liga depois de confirmar esse codigo; para SMS, o celular fica confirmado.
     */
    public function iniciar(AtivarMfaRequest $request): JsonResponse
    {
        return $this->service->iniciar($request->user(), $request->validated());
    }

    /**
     * Ativar: confirmar codigo.
     */
    public function confirmar(CodigoRequest $request): JsonResponse
    {
        return $this->service->confirmar($request->user(), $request->validated()['codigo']);
    }

    /**
     * Desativar.
     *
     * Pede a senha atual. Depois disso o login volta a pedir so a senha.
     */
    public function desativar(SenhaAtualRequest $request): JsonResponse
    {
        return $this->service->desativar($request->user(), $request->validated()['password']);
    }
}
