<?php

namespace App\Models;

use App\Support\Contato;
use App\Support\HorarioLocal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Estudante extends Model
{
    use HasFactory;

    protected $table = 'estudantes';

    protected $casts = [
        'days_of_week' => 'array',
    ];

    protected $fillable = [
        'name',
        'email',
        'cpf',
        'birth_date',
        'phone',
        'address',
        'days_of_week',
        'observation',
        'status',
        'situacao',
        'recadastro_pendente_id',
        'linha_id',
        'user_id',
        'inscricao_id',
        'instituicao_id',
    ];

    protected static function booted(): void
    {
        // O e-mail recebe o codigo de acesso e o link de senha. Mudou, vale so o
        // novo: a conta acompanha, e o que foi enviado ao antigo deixa de valer.
        static::updated(function (self $estudante) {
            // O celular do cadastro tambem recebe codigos por SMS da conta.
            if ($estudante->user_id !== null && $estudante->wasChanged('phone')) {
                $anterior = Contato::celular($estudante->getPrevious()['phone'] ?? null);

                if ($anterior !== null) {
                    CodigoVerificacao::invalidarEnviadosA($estudante->user_id, CodigoVerificacao::SMS, $anterior);
                }
            }

            if (! $estudante->wasChanged('email') || blank($estudante->email)) {
                return;
            }

            CodigoAcesso::where('cpf', $estudante->cpf)->delete();

            if ($estudante->user_id !== null) {
                User::whereKey($estudante->user_id)->update(['email' => $estudante->email]);
                CodigoVerificacao::invalidarEnviadosA($estudante->user_id, CodigoVerificacao::EMAIL);

                DB::table(config('auth.passwords.users.table'))
                    ->where('email', $estudante->getPrevious()['email'] ?? null)
                    ->delete();
            }
        });
    }

    public function inscricao()
    {
        return $this->belongsTo(Inscricao::class, 'inscricao_id');
    }

    /** Periodo cujo recadastro o estudante nao concluiu e por isso esta inativo. */
    public function recadastroPendente()
    {
        return $this->belongsTo(PeriodoReecadastro::class, 'recadastro_pendente_id');
    }

    /**
     * Inativo por nao ter concluido o recadastro: ainda pode envia-lo atrasado
     * e volta a ativo quando a responsavel aprovar.
     */
    public function deveRecadastro(): bool
    {
        return $this->situacao === 'Inativo' && $this->recadastro_pendente_id !== null;
    }

    /** Pode entrar no recadastro: esta ativo ou deve o recadastro. */
    public function podeRecadastrar(): bool
    {
        return $this->situacao === 'Ativo' || $this->deveRecadastro();
    }

    /**
     * Ativos que nao concluiram o recadastro do periodo: sem solicitacao
     * aprovada nem em analise. "Em analise" esta com a responsavel, nao com o
     * estudante. Quem entrou no transporte depois que o periodo comecou acabou
     * de mandar tudo na inscricao e fica de fora.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeSemRecadastro(Builder $query, PeriodoReecadastro $periodo): Builder
    {
        $emDia = SolicitacaoReecadastro::where('periodo_id', $periodo->id)
            ->whereIn('status', ['Aprovado', 'Em analise'])
            ->whereNotNull('estudante_id')
            ->select('estudante_id');

        return $query->where('situacao', 'Ativo')
            ->whereNotIn('id', $emDia)
            ->where('created_at', '<', HorarioLocal::inicioDoDia($periodo->data_inicio));
    }

    public function instituicao()
    {
        return $this->belongsTo(Instituicao::class, 'instituicao_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function linha()
    {
        return $this->belongsTo(Linha::class, 'linha_id');
    }

    public function solicitacoes_reecadastro()
    {
        return $this->hasMany(SolicitacaoReecadastro::class, 'estudante_id');
    }

    public function frequencias()
    {
        return $this->hasMany(Frequencia::class, 'estudante_id');
    }

    public function avisos_frequencia()
    {
        return $this->hasMany(AvisoFrequencia::class, 'estudante_id');
    }

    public function dispositivos()
    {
        return $this->hasMany(DispositivoEstudante::class, 'estudante_id');
    }

    /** A instalacao de navegador autorizada, se houver. Ha no maximo uma. */
    public function dispositivoAtivo()
    {
        return $this->hasOne(DispositivoEstudante::class, 'estudante_id')
            ->where('status', DispositivoEstudante::ATIVO);
    }

    public function solicitacoesDispositivo()
    {
        return $this->hasMany(SolicitacaoDispositivo::class, 'estudante_id');
    }

    public function autorizacoesLinha()
    {
        return $this->hasMany(AutorizacaoLinha::class, 'estudante_id');
    }

    public function presencas()
    {
        return $this->hasMany(Presenca::class, 'estudante_id');
    }
}
