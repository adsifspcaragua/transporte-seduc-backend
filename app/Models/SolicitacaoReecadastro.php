<?php

namespace App\Models;

use App\Support\HorarioLocal;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SolicitacaoReecadastro extends Model
{
    use HasFactory;

    protected $table = 'solicitacoes_reecadastro';

    protected $fillable = [
        'estudante_id',
        'periodo_id',
        'status',
        'observacoes',
        'campos_pendentes',
        'prazo_matricula',
        'prazo_cronograma',
        'cronograma_vencido_em',
        'aceite_veracidade',
        'aceite_ciencia',
        'access_token',
        'token_expira_em',
        'enviada_em',
        'analisado_por',
        'analisado_em',
    ];

    protected $hidden = [
        'access_token',
    ];

    protected $casts = [
        'prazo_matricula' => 'boolean',
        'prazo_cronograma' => 'boolean',
        'aceite_veracidade' => 'boolean',
        'aceite_ciencia' => 'boolean',
        'token_expira_em' => 'datetime',
        'cronograma_vencido_em' => 'datetime',
        'enviada_em' => 'datetime',
        'analisado_em' => 'datetime',
        'campos_pendentes' => 'array',
    ];

    /**
     * Campos do cadastro que a responsavel pode devolver para correcao.
     *
     * Espelha o que o estudante consegue editar no recadastro: apontar um campo
     * que ele nao pode mexer so geraria uma pendencia sem saida.
     */
    public const CAMPOS_CORRIGIVEIS = [
        'name' => 'Nome completo',
        'rg' => 'RG',
        'father_name' => 'Nome do pai',
        'mother_name' => 'Nome da mãe',
        'birth_date' => 'Data de nascimento',
        'phone' => 'Telefone',
        'email' => 'E-mail',
        'cep' => 'CEP',
        'address' => 'Endereço',
        'number' => 'Número',
        'complement' => 'Complemento',
        'neighborhood' => 'Bairro',
        'city' => 'Cidade',
        'instituicao_id' => 'Instituição',
        'course' => 'Curso',
        'semester' => 'Semestre',
        'expected_completion' => 'Previsão de conclusão',
        'shift' => 'Turno',
        'city_destination' => 'Cidade de destino',
    ];

    /** @return list<string> */
    public static function camposCorrigiveis(): array
    {
        return array_keys(self::CAMPOS_CORRIGIVEIS);
    }

    public function estudante()
    {
        return $this->belongsTo(Estudante::class, 'estudante_id');
    }

    public function periodo()
    {
        return $this->belongsTo(PeriodoReecadastro::class, 'periodo_id');
    }

    public function documentos()
    {
        return $this->hasMany(DocumentacaoReecadastro::class, 'solicitacao_id');
    }

    public function analisadoPor()
    {
        return $this->belongsTo(User::class, 'analisado_por');
    }

    /** O estudante ainda pode enviar ou reenviar arquivos. */
    public function aceitaEnvio(): bool
    {
        return in_array($this->status, ['Pendente', 'Pendencia'], true);
    }

    /**
     * Enviou o recadastro sem o cronograma de aulas (pediu o prazo) e ainda não
     * entregou um válido.
     */
    public function aguardaCronograma(): bool
    {
        if (! $this->prazo_cronograma) {
            return false;
        }

        $cronograma = $this->documentos->firstWhere('type', 'cronograma_aulas');

        return ! $cronograma || $cronograma->status === 'Rejeitado';
    }

    /**
     * Recadastro que o estudante inativo deve: ele ainda pode enviá-lo depois
     * do fechamento do período, e volta a ativo quando a responsável aprovar.
     */
    public function atrasada(): bool
    {
        return $this->estudante?->deveRecadastro() === true
            && (int) $this->estudante->recadastro_pendente_id === (int) $this->periodo_id;
    }

    /**
     * Pode mandar só o cronograma, mesmo com o recadastro em análise, aprovado
     * ou com o período já fechado: até o prazo extra definido no período, ou
     * depois dele, por quem ficou inativo por não ter mandado.
     */
    public function recebeCronogramaNoPrazoExtra(): bool
    {
        if (! $this->aguardaCronograma() || $this->status === 'Rejeitado') {
            return false;
        }

        $ate = $this->periodo?->prazoCronogramaAte();

        return ($ate !== null && HorarioLocal::hoje()->toDateString() <= $ate->toDateString())
            || $this->atrasada();
    }

    /**
     * Com o período fechado, entra no recadastro só quem ainda pode mandar o
     * cronograma ou deve o recadastro.
     */
    public static function podeEntrarComPeriodoFechado(Estudante $estudante): bool
    {
        return $estudante->deveRecadastro() || static::comCronogramaNoPrazoExtra($estudante) !== null;
    }

    /**
     * Recadastro em que o estudante entra: o do período aberto; com tudo
     * fechado, o que ele deve ou o que ainda aceita o cronograma.
     */
    public static function paraEstudante(Estudante $estudante, ?PeriodoReecadastro $aberto): ?self
    {
        if ($aberto) {
            return static::firstOrCreate(
                ['estudante_id' => $estudante->id, 'periodo_id' => $aberto->id],
                ['status' => 'Pendente'],
            );
        }

        if ($estudante->deveRecadastro()) {
            return static::firstOrCreate(
                ['estudante_id' => $estudante->id, 'periodo_id' => $estudante->recadastro_pendente_id],
                ['status' => 'Pendente'],
            );
        }

        return static::comCronogramaNoPrazoExtra($estudante);
    }

    /**
     * Recadastro do estudante que ainda aceita o cronograma no prazo extra.
     * Serve para deixar entrar quem só precisa mandar o cronograma depois que o
     * período já fechou.
     */
    public static function comCronogramaNoPrazoExtra(Estudante $estudante): ?self
    {
        return static::with(['documentos', 'periodo'])
            ->where('estudante_id', $estudante->id)
            ->where('prazo_cronograma', true)
            ->latest('id')
            ->get()
            ->first(fn (self $solicitacao) => $solicitacao->recebeCronogramaNoPrazoExtra());
    }

    /** A homologação já decidiu sobre esta solicitação. */
    public function finalizada(): bool
    {
        return in_array($this->status, ['Aprovado', 'Rejeitado'], true);
    }
}
