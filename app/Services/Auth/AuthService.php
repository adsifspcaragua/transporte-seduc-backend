<?php

namespace App\Services\Auth;

use App\Models\CodigoVerificacao;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\TransientToken;

class AuthService
{
    /** Um desafio de login pode pedir reenvio por este tempo. */
    private const REENVIO_ATE_MINUTOS = 30;

    public function __construct(private readonly CodigoVerificacaoService $codigos) {}

    public function login(Request $request): JsonResponse
    {
        $portal = $request->validate([
            'portal' => ['sometimes', 'required', Rule::in(['administrativo', 'estudante'])],
        ])['portal'] ?? null;
        $result = $this->resolveAuthenticatedUser($request, $portal !== null);

        if ($result instanceof JsonResponse) {
            return $result;
        }

        if ($recusa = $this->recusarPortal($result, $portal)) {
            return $recusa;
        }

        if ($result->mfa_canal !== null) {
            return $this->desafiar($result, 'sessao', null, $portal);
        }

        Auth::guard('web')->login($result);
        $request->session()->regenerate();

        return response()->json([
            'user' => $result,
        ], 200);
    }

    public function tokenLogin(Request $request): JsonResponse
    {
        $result = $this->resolveAuthenticatedUser($request);

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $tokenName = trim((string) $request->input('device_name', 'insomnia'));

        if ($tokenName === '') {
            $tokenName = 'insomnia';
        }

        if ($result->mfa_canal !== null) {
            return $this->desafiar($result, 'token', $tokenName);
        }

        return $this->emitirToken($result, $tokenName);
    }

    /**
     * Segunda etapa do login: o codigo enviado ao e-mail ou celular entrega a
     * sessao ou o token que o primeiro passo (senha) pediu.
     */
    public function verificarMfa(Request $request): JsonResponse
    {
        $dados = $request->validate([
            'desafio_id' => ['required', 'uuid'],
            'codigo' => ['required', 'string', 'regex:/^\d{6}$/'],
        ], [
            'codigo.required' => 'Informe o código.',
            'codigo.regex' => 'O código tem 6 números.',
        ]);

        $registro = $this->desafioDeLogin($dados['desafio_id']);

        if (! $registro) {
            return $this->codigoRecusado();
        }

        $sessao = ($registro->contexto['modo'] ?? null) === 'sessao';

        if ($sessao && ! $request->hasSession()) {
            return response()->json([
                'message' => 'Conclua a entrada no mesmo navegador em que digitou a senha.',
            ], 400);
        }

        if (! $this->codigos->confirmar($registro, $dados['codigo'])) {
            return $this->codigoRecusado();
        }

        $user = $registro->user;

        if (! $user?->ativo) {
            return response()->json([
                'message' => 'Usuário inativo.',
            ], 403);
        }

        if ($recusa = $this->recusarPortal($user, $registro->contexto['portal'] ?? null)) {
            return $recusa;
        }

        if (! $sessao) {
            return $this->emitirToken($user, (string) ($registro->contexto['dispositivo'] ?? 'insomnia'));
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return response()->json([
            'user' => $user,
        ], 200);
    }

    /**
     * Novo codigo para um desafio de login recente, pelo mesmo canal.
     */
    public function reenviarMfa(Request $request): JsonResponse
    {
        $dados = $request->validate([
            'desafio_id' => ['required', 'uuid'],
        ]);

        $registro = $this->desafioDeLogin($dados['desafio_id']);

        if (! $registro || $registro->created_at->lt(now()->subMinutes(self::REENVIO_ATE_MINUTOS)) || ! $registro->user?->ativo || $registro->user->mfa_canal === null) {
            return response()->json([
                'message' => 'Esta tentativa de entrada expirou. Entre de novo com a sua senha.',
            ], 422);
        }

        $portal = $registro->contexto['portal'] ?? null;
        if ($recusa = $this->recusarPortal($registro->user, $portal)) {
            return $recusa;
        }

        return $this->desafiar($registro->user, (string) ($registro->contexto['modo'] ?? 'token'), $registro->contexto['dispositivo'] ?? null, $portal);
    }

    public function logout(Request $request): JsonResponse
    {
        $currentToken = $request->user()?->currentAccessToken();

        if ($currentToken && ! $currentToken instanceof TransientToken) {
            return response()->json([
                'message' => 'Use /api/auth/token/revoke para revogar token Bearer.',
            ], 400);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json([
            'message' => 'Logout realizado',
        ], 200);
    }

    public function tokenLogout(Request $request): JsonResponse
    {
        $currentToken = $request->user()?->currentAccessToken();

        if (! $currentToken || $currentToken instanceof TransientToken) {
            return response()->json([
                'message' => 'Nenhum token Bearer encontrado nesta requisição.',
            ], 400);
        }

        $currentToken->delete();

        return response()->json([
            'message' => 'Token revogado',
        ], 200);
    }

    /**
     * Senha certa com a verificacao em duas etapas ligada: envia o codigo e
     * devolve o desafio, sem sessao nem token ainda.
     */
    private function desafiar(User $user, string $modo, ?string $dispositivo, ?string $portal = null): JsonResponse
    {
        $contexto = ['modo' => $modo, 'dispositivo' => $dispositivo];
        if ($portal !== null) {
            $contexto['portal'] = $portal;
        }

        $registro = $this->codigos->recente($user, CodigoVerificacao::LOGIN);

        if ($registro) {
            if (($registro->contexto['modo'] ?? null) !== $modo || ($registro->contexto['portal'] ?? null) !== $portal) {
                return response()->json([
                    'message' => 'Já existe um código de entrada recente. Aguarde um minuto e tente novamente.',
                ], 429)->header('Retry-After', (string) CodigoVerificacaoService::INTERVALO_SEGUNDOS);
            }

            if ($modo === 'token') {
                $registro->update(['contexto' => $contexto]);
            }
        } else {
            if ($this->codigos->excedeuLimite($user, CodigoVerificacao::LOGIN)) {
                return response()->json([
                    'message' => 'Muitos códigos pedidos para esta conta. Aguarde e tente novamente mais tarde.',
                ], 429);
            }

            // SMS so com celular confirmado; se ele sumiu, o codigo vai por e-mail.
            $sms = $user->mfa_canal === CodigoVerificacao::SMS && $user->telefone !== null && $user->telefone_verificado_em !== null;
            $registro = $sms
                ? $this->codigos->emitir($user, CodigoVerificacao::LOGIN, CodigoVerificacao::SMS, $user->telefone, $contexto)
                : $this->codigos->emitir($user, CodigoVerificacao::LOGIN, CodigoVerificacao::EMAIL, (string) $user->email, $contexto);
        }

        $resumo = $this->codigos->resumo($registro);

        return response()->json([
            'mfa_requerido' => true,
            'data' => [
                'desafio_id' => $registro->public_id,
                ...$resumo,
            ],
            'message' => 'Enviamos um código para '.$resumo['destino_mascarado'].'.',
        ], 202);
    }

    private function desafioDeLogin(string $publicId): ?CodigoVerificacao
    {
        return CodigoVerificacao::where('public_id', $publicId)
            ->where('finalidade', CodigoVerificacao::LOGIN)
            ->whereNull('usado_em')
            ->with('user')
            ->first();
    }

    private function codigoRecusado(): JsonResponse
    {
        $mensagem = 'Código inválido ou expirado. Confira ou peça um novo código.';

        return response()->json([
            'message' => $mensagem,
            'errors' => ['codigo' => [$mensagem]],
        ], 422);
    }

    private function emitirToken(User $user, string $tokenName): JsonResponse
    {
        $expiresAt = $this->apiTokenExpiresAt();
        $token = $user->createToken($tokenName, ['*'], $expiresAt);

        return response()->json([
            'token_type' => 'Bearer',
            'access_token' => $token->plainTextToken,
            'expires_at' => $expiresAt?->toISOString(),
            'user' => $user,
        ], 200);
    }

    private function recusarPortal(User $user, ?string $portal): ?JsonResponse
    {
        if ($portal === null) {
            return null;
        }

        $permitido = $user->portalDeAcesso();
        if ($portal === $permitido) {
            return null;
        }

        return response()->json([
            'message' => match ($permitido) {
                'estudante' => 'Esta conta tem acesso ao Portal do Estudante.',
                'administrativo' => 'Esta conta tem acesso ao portal administrativo.',
                default => $portal === 'estudante'
                    ? 'Esta conta não tem acesso ao Portal do Estudante. Procure a equipe do transporte universitário.'
                    : 'Esta conta não tem acesso ao portal administrativo.',
            },
            'portal' => $permitido,
        ], 403);
    }

    private function resolveAuthenticatedUser(Request $request, bool $somenteCpf = false): User|JsonResponse
    {
        $validator = Validator::make(
            $request->all(),
            [
                'login' => ['required', 'string', 'max:255'],
                'password' => ['required', 'string', 'max:255'],
                'device_name' => ['nullable', 'string', 'max:255'],
            ],
            [
                'login.required' => $somenteCpf ? 'Informe o CPF.' : 'Informe o e-mail ou CPF.',
                'password.required' => 'Informe a senha.',
            ]
        );

        $validator->after(function ($validator) use ($request, $somenteCpf) {
            if ($validator->errors()->has('login')) {
                return;
            }

            $login = trim((string) $request->input('login', ''));
            $cpf = preg_replace('/\D/', '', $login);
            $isEmail = filter_var($login, FILTER_VALIDATE_EMAIL) !== false;

            if ($isEmail && ! $somenteCpf) {
                return;
            }

            if ($somenteCpf && ($isEmail || ! preg_match('/^[\d.\-\s]+$/', $login))) {
                $validator->errors()->add('login', 'Informe um CPF válido.');

                return;
            }

            if (! $this->isValidCpf($cpf)) {
                $validator->errors()->add('login', ! $somenteCpf && strlen($cpf) !== 11
                    ? 'Informe um e-mail válido ou um CPF válido.'
                    : 'Informe um CPF válido.');
            }
        });

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Dados inválidos.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $login = trim((string) $request->input('login'));
        $password = (string) $request->input('password');
        $user = User::porLogin($login);

        if (! $user || ! Hash::check($password, $user->password)) {
            return response()->json([
                'message' => 'Credenciais inválidas',
            ], 401);
        }

        if (! $user->ativo) {
            return response()->json([
                'message' => 'Usuário inativo.',
            ], 403);
        }

        return $user;
    }

    private function apiTokenExpiresAt(): ?DateTimeInterface
    {
        $expirationMinutes = config('auth.api_token_expiration_minutes');

        if (! is_numeric($expirationMinutes) || (int) $expirationMinutes <= 0) {
            return null;
        }

        return now()->addMinutes((int) $expirationMinutes);
    }

    private function isValidCpf(string $cpf): bool
    {
        $cpf = preg_replace('/\D/', '', $cpf);

        if (strlen($cpf) !== 11) {
            return false;
        }

        if (preg_match('/^(\d)\1{10}$/', $cpf)) {
            return false;
        }

        for ($t = 9; $t < 11; $t++) {
            $sum = 0;

            for ($i = 0; $i < $t; $i++) {
                $sum += ((int) $cpf[$i]) * (($t + 1) - $i);
            }

            $digit = ((10 * $sum) % 11) % 10;

            if ((int) $cpf[$t] !== $digit) {
                return false;
            }
        }

        return true;
    }
}
