<?php

namespace App\Rules;

use App\Models\Estudante;
use App\Models\Linha;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Impede alocar um estudante em uma linha que ja esta lotada.
 *
 * A capacidade da linha existia como numero no cadastro, mas nada a verificava:
 * dava para colocar mais estudantes do que o onibus comporta.
 *
 * So estudantes ativos ocupam vaga; inativo nao anda de onibus. Quem ja esta
 * ativo na linha nao e barrado: a regra so vale para quem entra. Sem isso, numa
 * linha acima da capacidade (o UNIBUS 1 nao tinha limite e veio assim) nenhum
 * cadastro dela poderia ser salvo, nem para corrigir um telefone.
 */
class LinhaComVaga implements ValidationRule
{
    public function __construct(private readonly ?int $estudanteId = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        $linha = Linha::find($value);

        if (! $linha) {
            return; // A regra `exists` cuida da linha inexistente.
        }

        $jaEstaNaLinha = $this->estudanteId !== null && Estudante::whereKey($this->estudanteId)
            ->where('linha_id', $linha->id)
            ->where('situacao', 'Ativo')
            ->exists();

        if ($jaEstaNaLinha) {
            return;
        }

        $ocupacao = Estudante::where('linha_id', $linha->id)
            ->where('situacao', 'Ativo')
            ->when($this->estudanteId, fn ($query) => $query->whereKeyNot($this->estudanteId))
            ->count();

        if ($ocupacao >= $linha->max_capacity) {
            $fail("A linha {$linha->name} está lotada ({$ocupacao} de {$linha->max_capacity} lugares).");
        }
    }
}
