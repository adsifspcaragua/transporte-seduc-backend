<?php

namespace App\Http\Resources\Classificacao;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A linha como ela aparece na tela publica de classificacao.
 *
 * Nao e a LinhaResource: aquela leva capacidade e ocupacao, que sao numeros de
 * gestao. Aqui so vai o que ajuda alguem de fora a escolher a fila certa.
 */
class LinhaPublicaResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
        ];
    }
}
