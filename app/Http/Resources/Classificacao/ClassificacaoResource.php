<?php

namespace App\Http\Resources\Classificacao;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Uma posicao da fila publica da lista de espera.
 *
 * A tela e aberta, sem login, entao aqui so entra o que a SEDUC decidiu tornar
 * publico: posicao, nome e data da inscricao. CPF, contato, endereco e dados
 * academicos ficam de fora de proposito — nao basta o front nao exibir, o dado
 * nao pode sair da API.
 */
class ClassificacaoResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            // Derivada da ordem da fila, nao e coluna: muda sozinha quando
            // alguem na frente e aprovado ou rejeitado.
            'posicao' => $this->posicao,
            'name' => $this->name,
            'inscrito_em' => $this->created_at,
        ];
    }
}
