<?php

namespace App\Services\Estudante;

use App\Models\Estudante;
use App\Models\Role;
use App\Models\User;
use App\Services\Auditoria\AuditoriaService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Throwable;

/**
 * Cria o login do estudante, ligado ao cadastro dele.
 *
 * E uma rota propria porque POST /api/users so cria contas da equipe. A senha
 * inicial e aleatoria e ninguem a conhece: o estudante define a sua pelo link
 * enviado ao e-mail do cadastro. Se o link vencer, vale o "esqueci a senha".
 *
 * Todo estudante precisa da conta (portal e presenca), entao ela nasce sozinha
 * na aprovacao da inscricao. A rota fica para quando isso nao foi possivel.
 */
class ContaEstudanteService
{
    public function __construct(private readonly AuditoriaService $auditoria) {}

    public const TEM_CONTA = 'tem_conta';

    public const INATIVO = 'inativo';

    public const SEM_EMAIL = 'sem_email';

    public const EM_USO = 'em_uso';

    /** Motivo => [status HTTP, mensagem]. */
    public const MOTIVOS = [
        self::TEM_CONTA => [409, 'Este estudante já tem uma conta.'],
        self::INATIVO => [422, 'Só estudantes com o benefício ativo podem receber uma conta.'],
        self::SEM_EMAIL => [422, 'O cadastro do estudante não tem e-mail para receber o link da senha.'],
        self::EM_USO => [409, 'Já existe uma conta com o e-mail ou o CPF deste estudante.'],
    ];

    public function criar(User $responsavel, Estudante $estudante): JsonResponse
    {
        try {
            $resultado = $this->garantir($responsavel, $estudante);

            if ($resultado['motivo'] !== null) {
                [$status, $mensagem] = self::MOTIVOS[$resultado['motivo']];

                return response()->json(['message' => $mensagem], $status);
            }

            return response()->json([
                'data' => [
                    'user_id' => $resultado['user']->id,
                    'estudante_id' => $estudante->id,
                    'convite_enviado' => $resultado['convite_enviado'],
                ],
                'message' => 'Conta criada. O estudante define a senha pelo link enviado ao e-mail do cadastro.',
            ], 201);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'Erro ao criar a conta do estudante'], 500);
        }
    }

    /**
     * Cria a conta quando o estudante ainda nao tem. Quando nao da, devolve o
     * motivo em vez de lancar: a aprovacao da inscricao e o comando seguem em
     * frente e so contam quem ficou sem conta.
     *
     * @return array{user: ?User, motivo: ?string, convite_enviado: bool}
     */
    public function garantir(?User $responsavel, Estudante $estudante, bool $enviarConvite = true): array
    {
        $motivo = $this->impedimento($estudante);

        if ($motivo !== null) {
            return ['user' => null, 'motivo' => $motivo, 'convite_enviado' => false];
        }

        try {
            $user = DB::transaction(function () use ($estudante) {
                $user = User::create([
                    'name' => $estudante->name,
                    'email' => $estudante->email,
                    'cpf' => $estudante->cpf,
                    'data_nascimento' => $estudante->birth_date,
                    'password' => Str::random(40),
                    'ativo' => true,
                ]);

                $user->roles()->sync(Role::where('title', 'estudante')->pluck('id'));
                $estudante->update(['user_id' => $user->id]);

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            return ['user' => null, 'motivo' => self::TEM_CONTA, 'convite_enviado' => false];
        }

        $convite = $enviarConvite && $this->enviarConvite($user);
        $this->auditoria->registrar($responsavel, 'estudante.conta.criar', $estudante, [
            'user_id' => $user->id,
            'convite_enviado' => $convite,
        ]);

        return ['user' => $user, 'motivo' => null, 'convite_enviado' => $convite];
    }

    /**
     * Manda de novo o link para definir a senha. E o que o comando usa na troca
     * do UNIBUS 1 pelo novo sistema, para quem teve a conta criada sem convite.
     */
    public function reenviarConvite(Estudante $estudante): bool
    {
        $user = $estudante->user;

        return $user !== null && $user->ativo && $this->enviarConvite($user);
    }

    /** Por que a conta nao pode ser criada agora, ou null quando pode. */
    public function impedimento(Estudante $estudante): ?string
    {
        if ($estudante->user_id !== null) {
            return self::TEM_CONTA;
        }

        if ($estudante->situacao !== 'Ativo') {
            return self::INATIVO;
        }

        if (blank($estudante->email)) {
            return self::SEM_EMAIL;
        }

        // Conta existente nao e aproveitada: ligar um estudante a conta de
        // outra pessoa daria a ela o acesso dele, e vice-versa.
        $emUso = User::where('email', $estudante->email)
            ->orWhereRaw("REPLACE(REPLACE(cpf, '.', ''), '-', '') = ?", [preg_replace('/\D/', '', $estudante->cpf)])
            ->exists();

        return $emUso ? self::EM_USO : null;
    }

    /**
     * Falha de e-mail nao desfaz a conta: o estudante ainda pode pedir o link
     * pelo "esqueci a senha".
     */
    private function enviarConvite(User $user): bool
    {
        try {
            return Password::sendResetLink(['email' => $user->email]) === Password::ResetLinkSent;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
