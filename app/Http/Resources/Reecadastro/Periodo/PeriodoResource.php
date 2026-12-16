<?php

namespace App\Http\Resources\Reecadastro\Periodo;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PeriodoResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ano' => $this->ano,
            'semestre' => $this->semestre,
            'referencia' => $this->referencia,
            'data_inicio' => $this->data_inicio?->toDateString(),
            'data_fim' => $this->data_fim?->toDateString(),
            // A data escolhida pela responsavel (null: ate o fim do
            // recadastro) e o prazo que de fato vale para o cronograma.
            'cronograma_ate' => $this->cronograma_ate?->toDateString(),
            'prazo_cronograma_ate' => $this->prazoCronogramaAte()?->toDateString(),
            'status' => $this->status,
            'observacoes' => $this->observacoes,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
