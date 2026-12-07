<?php

namespace App\Services\Auth;

use App\Models\CodigoVerificacao;
use App\Models\User;
use App\Services\Auditoria\AuditoriaService;
use App\Support\Contato;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Throwable;

/**
 * Ligar e desligar a verificacao em duas etapas da propria conta. Ligar pede a
 * senha e um codigo enviado ao canal escolhido: so liga por SMS quem provou
 * que recebe naquele celular.
 */
class VerificacaoDuasEtapasService
{
    public function __construct(
        private readonly CodigoVerificacaoService $codigos,
        private readonly AuditoriaService $auditoria,
    ) {}

    public function estado(User $user): JsonResponse
    {
        return response()->json(['data' => $this->dados($user)]);
    }

    /**
     * @param  array{canal: string, password: string, telefone?: string|null}  $dados
     */
    public function iniciar(User $user, array $dados): JsonResponse
    {
        try {
            if (! Hash::check($dados['password'], $user->password)) {
                return $this->erro('password', 'Senha incorreta.');
            }

            if ($dados['canal'] === CodigoVerificacao::SMS) {
                $destino = filled($dados['telefone'] ?? null) ? Contato::celular($dados['telefone']) : $user->celularParaCodigo();

                if ($destino === null) {
                    return $this->erro('telefone', 'Informe um celular com DDD, por exemplo (12) 99999-9999.');
                }
            } else {
                $destino = (string) $user->email;

                if ($destino === '') {
                    return $this->erro('canal', 'Esta conta não tem e-mail. Use o SMS ou peça à gestão para cadastrar um e-mail.');
                }
            }

            $registro = $this->codigos->recente($user, CodigoVerificacao::ATIVAR_MFA);

            if (! $registro || $registro->canal !== $dados['canal'] || $registro->destino !== $destino) {
                if ($this->codigos->excedeuLimite($user, CodigoVerificacao::ATIVAR_MFA)) {
                    return response()->json([
                        'message' => 'Muitos códigos pedidos para esta conta. Aguarde e tente novamente mais tarde.',
                    ], 429);
                }

                $registro = $this->codigos->emitir($user, CodigoVerificacao::ATIVAR_MFA, $dados['canal'], $destino);
            }

            $resumo = $this->codigos->resumo($registro);

            return response()->json([
                'data' => $resumo,
                'message' => 'Enviamos um código para '.$resumo['destino_mascarado'].'. Digite-o para ativar.',
            ], 202);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'Erro ao enviar o código'], 500);
        }
    }

    public function confirmar(User $user, string $codigo): JsonResponse
    {
        $registro = $this->codigos->pendente($user, CodigoVerificacao::ATIVAR_MFA);

        if (! $registro || ! $this->codigos->confirmar($registro, $codigo)) {
            return $this->erro('codigo', 'Código inválido ou expirado. Confira ou peça um novo código.');
        }

        $mudancas = ['mfa_canal' => $registro->canal];

        if ($registro->canal === CodigoVerificacao::SMS) {
            $mudancas['telefone'] = $registro->destino;
            $mudancas['telefone_verificado_em'] = now();
        }

        $antes = $user->mfa_canal;
        $user->forceFill($mudancas)->save();
        $this->auditoria->registrar($user, 'conta.mfa.ativar', $user, ['antes' => $antes, 'depois' => $registro->canal]);

        return response()->json([
            'data' => $this->dados($user),
            'message' => 'Verificação em duas etapas ativada.',
        ]);
    }

    public function desativar(User $user, string $senha): JsonResponse
    {
        if (! Hash::check($senha, $user->password)) {
            return $this->erro('password', 'Senha incorreta.');
        }

        $antes = $user->mfa_canal;
        $user->forceFill(['mfa_canal' => null])->save();
        $this->auditoria->registrar($user, 'conta.mfa.desativar', $user, ['antes' => $antes]);

        return response()->json([
            'data' => $this->dados($user),
            'message' => 'Verificação em duas etapas desativada.',
        ]);
    }

    /**
     * Para quem perdeu o celular ou o acesso ao e-mail: a gestao desliga, com
     * motivo, e a pessoa volta a entrar so com a senha.
     */
    public function desativarPelaGestao(User $gestor, User $user, string $motivo): JsonResponse
    {
        if ($user->mfa_canal === null) {
            return response()->json(['message' => 'A verificação em duas etapas já está desativada nesta conta.'], 409);
        }

        $antes = $user->mfa_canal;
        $user->forceFill(['mfa_canal' => null])->save();
        $this->auditoria->registrar($gestor, 'conta.mfa.desativar_gestao', $user, ['antes' => $antes], $motivo);

        return response()->json([
            'data' => $this->dados($user),
            'message' => 'Verificação em duas etapas desativada. A pessoa volta a entrar só com a senha.',
        ]);
    }

    /**
     * @return array{mfa_ativa: bool, canal: string|null, email_mascarado: string|null, celular_mascarado: string|null, celular_confirmado: bool}
     */
    private function dados(User $user): array
    {
        $celular = $user->celularParaCodigo();

        return [
            'mfa_ativa' => $user->mfa_canal !== null,
            'canal' => $user->mfa_canal,
            'email_mascarado' => filled($user->email) ? Contato::mascararEmail($user->email) : null,
            'celular_mascarado' => $celular ? Contato::mascararCelular($celular) : null,
            'celular_confirmado' => $user->telefone !== null && $user->telefone_verificado_em !== null,
        ];
    }

    private function erro(string $campo, string $mensagem): JsonResponse
    {
        return response()->json([
            'message' => $mensagem,
            'errors' => [$campo => [$mensagem]],
        ], 422);
    }
}
