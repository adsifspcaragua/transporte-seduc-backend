<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class PeriodoReecadastro extends Model
{
    use HasFactory;

    protected $table = 'periodos_reecadastro';

    protected $fillable = [
        'ano',
        'semestre',
        'data_inicio',
        'data_fim',
        'cronograma_ate',
        'status',
        'observacoes',
    ];

    protected $casts = [
        'data_inicio' => 'date',
        'data_fim' => 'date',
        'cronograma_ate' => 'date',
    ];

    public function solicitacoes()
    {
        return $this->hasMany(SolicitacaoReecadastro::class, 'periodo_id');
    }

    /**
     * Período atualmente liberado para os estudantes recadastrarem.
     * Só existe um por vez (garantido pelo PeriodoReecadastroService).
     */
    public static function aberto(): ?self
    {
        return static::where('status', 'Aberto')->latest('data_inicio')->first();
    }

    /**
     * Último dia em que quem declarou não ter o cronograma de aulas ainda pode
     * enviá-lo: a data que a responsável escolheu no período, ou o fim do
     * recadastro quando ela não escolheu. Nunca antes do fim do recadastro.
     * Só vale para esse documento e só para quem pediu o prazo — os demais
     * seguem o recadastro.
     */
    public function prazoCronogramaAte(): ?Carbon
    {
        if (! $this->data_fim) {
            return null;
        }

        return $this->cronograma_ate && $this->cronograma_ate->greaterThan($this->data_fim)
            ? $this->cronograma_ate->copy()
            : $this->data_fim->copy();
    }

    /** Rótulo do período no formato usado pela secretaria (ex.: 2026/1). */
    public function getReferenciaAttribute(): string
    {
        return $this->ano.'/'.$this->semestre;
    }
}
