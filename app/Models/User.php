<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Support\Contato;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'cpf_normalizado'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'cpf',
        'matricula',
        'data_nascimento',
        'ativo',
    ];

    /**
     * Cache de permissões resolvidas dentro de uma mesma requisição.
     *
     * @var array<string, bool>|null
     */
    private ?array $resolvedPermissions = null;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'telefone_verificado_em' => 'datetime',
            'password' => 'hashed',
            'ativo' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Codigos enviados ao e-mail ou ao celular anterior deixam de valer.
        static::updated(function (self $user) {
            if ($user->wasChanged('email')) {
                CodigoVerificacao::invalidarEnviadosA($user->id, CodigoVerificacao::EMAIL);
            }

            $celularAnterior = $user->getPrevious()['telefone'] ?? null;

            if ($user->wasChanged('telefone') && $celularAnterior !== null) {
                CodigoVerificacao::invalidarEnviadosA($user->id, CodigoVerificacao::SMS, $celularAnterior);
            }
        });
    }

    /**
     * A conta pelo login digitado: e-mail ou CPF (com ou sem pontuacao).
     */
    public static function porLogin(string $login): ?self
    {
        $login = trim($login);

        if (filter_var($login, FILTER_VALIDATE_EMAIL)) {
            return static::where('email', $login)->first();
        }

        $cpf = preg_replace('/\D/', '', $login);

        if (strlen($cpf) !== 11) {
            return null;
        }

        return static::whereRaw(
            "REPLACE(REPLACE(cpf, '.', ''), '-', '') = ?",
            [$cpf]
        )->first();
    }

    /**
     * Cadastro de estudante ligado a esta conta, quando for de estudante.
     */
    public function estudante(): HasOne
    {
        return $this->hasOne(Estudante::class);
    }

    /**
     * Celular que recebe codigos por SMS: o confirmado na conta ou, para
     * estudante, o do cadastro (o mesmo usado pelo atendimento).
     */
    public function celularParaCodigo(): ?string
    {
        if ($this->telefone !== null && $this->telefone_verificado_em !== null) {
            return $this->telefone;
        }

        return Contato::celular($this->estudante?->phone);
    }

    /**
     * Cargos (roles) atribuídos ao usuário.
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_user');
    }

    /**
     * Linhas que o usuário conduz como motorista.
     */
    public function linhas(): HasMany
    {
        return $this->hasMany(Linha::class, 'motorista_id');
    }

    /**
     * Verifica se o usuário possui algum dos cargos informados (por título).
     */
    public function hasRole(string ...$titles): bool
    {
        return $this->roles->whereIn('title', $titles)->isNotEmpty();
    }

    /**
     * @return list<string>
     */
    public function roleTitles(): array
    {
        return $this->roles
            ->pluck('title')
            ->values()
            ->all();
    }

    public function perfilDeAcesso(): ?string
    {
        $permissoesSemRotaAdministrativa = ['presencas.registrar', 'frequencias.todas'];
        if ($this->hasRole('admin') || array_diff($this->permissionTitles(), $permissoesSemRotaAdministrativa) !== []) {
            return 'administrativo';
        }

        return $this->hasRole('estudante') && $this->hasPermission('presencas.registrar')
            ? 'estudante'
            : null;
    }

    public function portalDeAcesso(): ?string
    {
        $perfil = $this->perfilDeAcesso();

        return $perfil === 'estudante' && ! $this->estudante()->exists() ? null : $perfil;
    }

    /**
     * @return list<string>
     */
    public function permissionTitles(): array
    {
        if ($this->hasRole('admin')) {
            return Permission::query()
                ->orderBy('title')
                ->pluck('title')
                ->all();
        }

        return $this->roles
            ->loadMissing('permissions')
            ->pluck('permissions')
            ->flatten()
            ->pluck('title')
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Verifica se o usuário possui a permissão informada (por título),
     * considerando as permissões de todos os seus cargos.
     */
    public function hasPermission(string $title): bool
    {
        if ($this->resolvedPermissions === null) {
            $this->resolvedPermissions = $this->roles
                ->loadMissing('permissions')
                ->pluck('permissions')
                ->flatten()
                ->pluck('title')
                ->flip()
                ->map(fn () => true)
                ->all();
        }

        return isset($this->resolvedPermissions[$title]);
    }
}
