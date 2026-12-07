<?php

namespace App\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\Dispositivo\MotivoRequest;
use App\Http\Requests\User\StoreUserRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Models\User;
use App\Services\Auth\VerificacaoDuasEtapasService;
use App\Services\User\UserService;

/**
 * @group Usuarios
 *
 * Rotas para gerenciamento de usuarios do sistema.
 *
 * @authenticated
 */
class UserController extends Controller
{
    public function __construct(private readonly UserService $userService) {}

    /**
     * Listar usuarios.
     *
     * Retorna todos os usuarios cadastrados.
     */
    public function index()
    {
        return $this->userService->index();
    }

    /**
     * Listar motoristas ativos.
     *
     * Retorna apenas identificador e nome para o vínculo com linhas.
     */
    public function motoristas()
    {
        return $this->userService->motoristas();
    }

    /**
     * Cadastrar usuario.
     *
     * Cria um novo usuario do sistema.
     */
    public function store(StoreUserRequest $request)
    {
        return $this->userService->store($request->validated());
    }

    /**
     * Exibir usuario.
     *
     * Retorna os dados de um usuario especifico.
     *
     * @urlParam user integer required ID do usuario. Example: 1
     */
    public function show(string $id)
    {
        return $this->userService->show($id);
    }

    /**
     * Atualizar usuario.
     *
     * Atualiza os dados de um usuario existente.
     *
     * @urlParam user integer required ID do usuario. Example: 1
     */
    public function update(UpdateUserRequest $request, User $user)
    {
        return $this->userService->update($request->validated(), $user);
    }

    /**
     * Remover usuario.
     *
     * Remove um usuario cadastrado.
     *
     * @urlParam user integer required ID do usuario. Example: 1
     */
    public function destroy(string $id)
    {
        return $this->userService->destroy($id);
    }

    /**
     * Inativar usuario.
     *
     * Marca o usuario como inativo, bloqueando o login sem remover o registro.
     *
     * @urlParam user integer required ID do usuario. Example: 1
     */
    public function inativar(User $user)
    {
        return $this->userService->inativar($user);
    }

    /**
     * Ativar usuario.
     *
     * Reativa um usuario previamente inativado.
     *
     * @urlParam user integer required ID do usuario. Example: 1
     */
    public function ativar(User $user)
    {
        return $this->userService->ativar($user);
    }

    /**
     * Desativar verificacao em duas etapas.
     *
     * Para quem perdeu o celular ou o acesso ao e-mail: a pessoa volta a
     * entrar so com a senha. Exige motivo, registrado na auditoria.
     *
     * @urlParam user integer required ID do usuario. Example: 1
     */
    public function desativarMfa(MotivoRequest $request, User $user, VerificacaoDuasEtapasService $mfa)
    {
        return $mfa->desativarPelaGestao($request->user(), $user, $request->validated()['motivo']);
    }
}
