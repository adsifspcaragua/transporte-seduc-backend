<?php

namespace App\Services\Auth;

use App\Models\CodigoVerificacao;
use App\Models\User;
use App\Services\Auditoria\AuditoriaService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProfileService
{
    public function __construct(private readonly AuditoriaService $auditoria) {}

    public function changePassword(User $authenticated, string $currentPassword, string $password, ?string $sessionId = null): void
    {
        $user = DB::transaction(function () use ($authenticated, $currentPassword, $password, $sessionId) {
            $user = User::query()->lockForUpdate()->findOrFail($authenticated->getKey());

            abort_unless($user->ativo, 403);

            if (! Hash::check($currentPassword, $user->password)) {
                throw ValidationException::withMessages(['current_password' => 'A senha atual está incorreta.']);
            }

            $user->forceFill([
                'password' => $password,
                'remember_token' => Str::random(60),
            ])->save();

            $user->tokens()->delete();
            if (config('session.driver') === 'database') {
                DB::connection(config('session.connection'))->table(config('session.table'))
                    ->where('user_id', $user->id)
                    ->when($sessionId !== null, fn ($query) => $query->where('id', '!=', $sessionId))
                    ->delete();
            }
            Password::broker()->deleteToken($user);
            CodigoVerificacao::query()->whereBelongsTo($user)->whereNull('usado_em')->update(['usado_em' => now()]);
            $this->auditoria->registrar($user, 'conta.senha.alterar', $user);

            return $user;
        });

        // O Sanctum grava o hash atualizado na sessão que iniciou a troca.
        $authenticated->password = $user->password;
    }
}
