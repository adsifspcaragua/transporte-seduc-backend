<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Codigo de uso unico enviado ao e-mail ou celular de uma conta.
 */
class CodigoVerificacao extends Model
{
    use MassPrunable;

    public const LOGIN = 'login';

    public const ATIVAR_MFA = 'ativar_mfa';

    public const REDEFINIR_SENHA = 'redefinir_senha';

    public const ALTERAR_EMAIL = 'alterar_email';

    public const ALTERAR_TELEFONE = 'alterar_telefone';

    public const EMAIL = 'email';

    public const SMS = 'sms';

    public const CANAIS = [self::EMAIL, self::SMS];

    protected $table = 'codigos_verificacao';

    protected $fillable = [
        'user_id',
        'finalidade',
        'canal',
        'destino',
        'codigo_hash',
        'tentativas',
        'contexto',
        'expira_em',
        'usado_em',
    ];

    protected $hidden = [
        'codigo_hash',
    ];

    protected $casts = [
        'tentativas' => 'integer',
        'contexto' => 'array',
        'expira_em' => 'datetime',
        'usado_em' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(fn (self $codigo) => $codigo->public_id ??= (string) Str::uuid());
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function pendente(): bool
    {
        return $this->usado_em === null && $this->expira_em->isFuture();
    }

    /**
     * O e-mail ou o celular da conta mudou: o que foi enviado ao antigo deixa
     * de valer.
     */
    public static function invalidarEnviadosA(int $userId, string $canal, ?string $destino = null): void
    {
        static::where('user_id', $userId)
            ->where('canal', $canal)
            ->when($destino !== null, fn ($q) => $q->where('destino', $destino))
            ->whereNull('usado_em')
            ->update(['usado_em' => now()]);
    }

    /** Passada a contagem de envios por hora, nao servem para nada. */
    public function prunable(): Builder
    {
        return static::where('expira_em', '<', now()->subDay());
    }
}
