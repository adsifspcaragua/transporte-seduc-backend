<?php

namespace App\Services\Auth;

use App\Models\CodigoVerificacao;
use App\Models\User;
use App\Services\Auditoria\AuditoriaService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Throwable;

class PasswordResetService
{
    public function __construct(
        private readonly CodigoVerificacaoService $codigos,
        private readonly AuditoriaService $auditoria,
    ) {}

    /**
     * Envia um codigo de 6 digitos para o e-mail ou o celular da conta.
     *
     * Resposta sempre a mesma (200) para nao revelar se a conta existe, se tem
     * celular ou se o limite de envios foi atingido.
     */
    public function enviarCodigo(string $login, string $canal): JsonResponse
    {
        try {
            $user = User::porLogin($login);
            $destino = match (true) {
                ! $user?->ativo => null,
                $canal === CodigoVerificacao::SMS => $user->celularParaCodigo(),
                default => filled($user->email) ? $user->email : null,
            };

            if ($destino !== null
                && ! $this->codigos->recente($user, CodigoVerificacao::REDEFINIR_SENHA)
                && ! $this->codigos->excedeuLimite($user, CodigoVerificacao::REDEFINIR_SENHA)) {
                $this->codigos->emitir($user, CodigoVerificacao::REDEFINIR_SENHA, $canal, $destino);
            }
        } catch (Throwable $e) {
            report($e);
        }

        return response()->json([
            'data' => [
                'canal' => $canal,
                'validade_minutos' => CodigoVerificacaoService::VALIDADE_MINUTOS,
                'reenvio_em_segundos' => CodigoVerificacaoService::INTERVALO_SEGUNDOS,
            ],
            'message' => $canal === CodigoVerificacao::SMS
                ? 'Se houver uma conta com celular cadastrado, enviamos um código por SMS.'
                : 'Se houver uma conta com este login, enviamos um código para o e-mail cadastrado.',
        ], 200);
    }

    /**
     * Troca a senha com o codigo recebido. Encerra os tokens de acesso: quem
     * redefine a senha pode estar tirando alguem da conta.
     *
     * @param  array{login: string, codigo: string, password: string}  $dados
     */
    public function redefinirComCodigo(array $dados): JsonResponse
    {
        $user = User::porLogin($dados['login']);
        $registro = $user?->ativo ? $this->codigos->pendente($user, CodigoVerificacao::REDEFINIR_SENHA) : null;

        if (! $registro || ! $this->codigos->confirmar($registro, $dados['codigo'])) {
            $mensagem = 'Código inválido ou expirado. Confira ou peça um novo código.';

            return response()->json([
                'message' => $mensagem,
                'errors' => ['codigo' => [$mensagem]],
            ], 422);
        }

        $this->trocarSenha($user, $dados['password']);
        $this->auditoria->registrar($user, 'conta.senha.redefinir', $user, ['canal' => $registro->canal]);

        return response()->json([
            'message' => 'Senha redefinida com sucesso.',
        ], 200);
    }

    private function trocarSenha(User $user, string $password): void
    {
        $user->forceFill([
            'password' => Hash::make($password),
            'remember_token' => Str::random(60),
        ])->save();
        $user->tokens()->delete();

        event(new PasswordReset($user));
    }

    /**
     * Envia o link de redefinição de senha.
     *
     * Resposta sempre genérica (200) para não revelar se o e-mail existe (anti-enumeração).
     */
    public function sendResetLink(string $email): JsonResponse
    {
        Password::sendResetLink(['email' => $email]);

        return response()->json([
            'message' => 'Se o e-mail estiver cadastrado, enviaremos um link de redefinição.',
        ], 200);
    }

    /**
     * Redefine a senha a partir do token recebido por e-mail.
     *
     * @param  array<string, mixed>  $data
     */
    public function reset(array $data): JsonResponse
    {
        $status = Password::reset(
            $data,
            fn (User $user, string $password) => $this->trocarSenha($user, $password)
        );

        if ($status === Password::PasswordReset) {
            return response()->json([
                'message' => 'Senha redefinida com sucesso.',
            ], 200);
        }

        return response()->json([
            'message' => 'Não foi possível redefinir a senha. Token inválido ou expirado.',
        ], 422);
    }
}
