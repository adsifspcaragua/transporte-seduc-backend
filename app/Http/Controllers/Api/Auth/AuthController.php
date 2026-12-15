<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Services\Auth\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Autenticacao
 *
 * Rotas para login por sessao, emissao de token Bearer e encerramento de acesso.
 */
class AuthController extends Controller
{
    public function __construct(private readonly AuthService $authService) {}

    /**
     * Login com sessao.
     *
     * Autentica um usuario usando e-mail ou CPF e cria uma sessao web.
     *
     * @unauthenticated
     *
     * @bodyParam login string required E-mail ou CPF do usuario. Example: usuario@example.com
     * @bodyParam password string required Senha do usuario. Example: password
     * @bodyParam portal string Portal solicitado: administrativo ou estudante. Informe CPF quando enviar este campo. Example: estudante
     */
    public function login(Request $request): JsonResponse
    {
        return $this->authService->login($request);
    }

    /**
     * Gerar token de acesso.
     *
     * Autentica um usuario usando e-mail ou CPF e retorna um token Bearer para uso nas rotas protegidas.
     *
     * @unauthenticated
     *
     * @bodyParam login string required E-mail ou CPF do usuario. Example: usuario@example.com
     * @bodyParam password string required Senha do usuario. Example: password
     * @bodyParam device_name string Nome do dispositivo usado para identificar o token. Example: insomnia
     */
    public function tokenLogin(Request $request): JsonResponse
    {
        return $this->authService->tokenLogin($request);
    }

    /**
     * Concluir login com codigo.
     *
     * Segunda etapa para contas com verificacao em duas etapas: quando /login ou
     * /auth/token respondem 202 com `mfa_requerido`, envie aqui o `desafio_id`
     * recebido e o codigo que chegou por e-mail ou SMS. A resposta e a mesma do
     * login pedido (sessao ou token).
     *
     * @unauthenticated
     *
     * @bodyParam desafio_id string required Id do desafio devolvido pelo login. Example: 9b1f6c1e-2f3a-4c5d-8e9f-0a1b2c3d4e5f
     * @bodyParam codigo string required Codigo de 6 digitos. Example: 123456
     */
    public function verificarMfa(Request $request): JsonResponse
    {
        return $this->authService->verificarMfa($request);
    }

    /**
     * Reenviar codigo de login.
     *
     * Envia um novo codigo para o mesmo e-mail ou celular de um desafio de login
     * dos ultimos 30 minutos. Pedidos com menos de 1 minuto devolvem o mesmo
     * codigo, sem novo envio.
     *
     * @unauthenticated
     *
     * @bodyParam desafio_id string required Id do desafio devolvido pelo login. Example: 9b1f6c1e-2f3a-4c5d-8e9f-0a1b2c3d4e5f
     */
    public function reenviarMfa(Request $request): JsonResponse
    {
        return $this->authService->reenviarMfa($request);
    }

    /**
     * Encerrar sessao.
     *
     * Encerra a sessao web autenticada.
     */
    public function logout(Request $request): JsonResponse
    {
        return $this->authService->logout($request);
    }

    /**
     * Revogar token atual.
     *
     * Revoga o token Bearer enviado na requisicao atual.
     */
    public function tokenLogout(Request $request): JsonResponse
    {
        return $this->authService->tokenLogout($request);
    }
}
