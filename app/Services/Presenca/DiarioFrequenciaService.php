<?php

namespace App\Services\Presenca;

use App\Models\DiaSemOperacao;
use App\Models\Estudante;
use App\Models\Frequencia;
use App\Models\Linha;
use App\Models\Presenca;
use App\Models\Viagem;
use App\Support\HorarioLocal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Diario de classe do transporte: o mes dia a dia, por estudante.
 *
 * A presenca por QR so grava quem embarcou; a falta e deduzida aqui. Um dia so
 * vira falta quando, ao mesmo tempo:
 *   - o estudante escolheu usar o onibus naquele dia da semana (days_of_week,
 *     da inscricao ou do ultimo recadastro);
 *   - a linha dele teve viagem naquele dia, e nao cancelada;
 *   - o dia nao esta marcado como sem operacao (feriado, recesso);
 *   - o dia ja terminou e o estudante ja estava cadastrado;
 *   - e nao ha presenca nem justificativa.
 *
 * A chamada do motorista (Frequencia), quando existe, conta como registro
 * explicito: presenca, falta ou falta justificada.
 */
class DiarioFrequenciaService
{
    public const PRESENTE = 'presente';

    public const FALTA = 'falta';

    public const JUSTIFICADA = 'justificada';

    public const FERIADO = 'feriado';

    /** Dia da semana que o estudante disse que nao usa o onibus. */
    public const NAO_USA = 'nao_usa';

    /** A linha nao teve viagem neste dia. */
    public const SEM_VIAGEM = 'sem_viagem';

    /** Hoje, ainda sem presenca: so vira falta quando o dia acabar. */
    public const HOJE = 'hoje';

    public const FUTURO = 'futuro';

    /** Antes do cadastro do estudante. */
    public const ANTES = 'antes';

    /**
     * Diario de uma linha: os estudantes ativos nela e a situacao de cada dia.
     *
     * @return array<string, mixed>
     */
    public function daLinha(Linha $linha, ?string $mes = null): array
    {
        [$inicio, $fim] = $this->limites($mes);

        $estudantes = Estudante::query()
            ->where('linha_id', $linha->id)
            ->where('situacao', 'Ativo')
            ->orderBy('name')
            ->get(['id', 'name', 'days_of_week', 'linha_id', 'created_at']);

        $registros = $this->registros($estudantes, $inicio, $fim);

        return [
            'mes' => $inicio->format('Y-m'),
            'linha' => ['id' => $linha->id, 'name' => $linha->name],
            'dias' => $this->dias($inicio, $fim, $registros, $linha->id),
            'estudantes' => $estudantes->map(fn (Estudante $estudante) => [
                'id' => $estudante->id,
                'name' => $estudante->name,
                ...$this->doMes($estudante, $inicio, $fim, $registros),
            ])->values()->all(),
        ];
    }

    /**
     * Diario do proprio estudante, para o Portal do Estudante.
     *
     * @return array<string, mixed>
     */
    public function doEstudante(Estudante $estudante, ?string $mes = null): array
    {
        [$inicio, $fim] = $this->limites($mes);
        $registros = $this->registros(collect([$estudante]), $inicio, $fim);
        $linha = $estudante->linha_id ? Linha::find($estudante->linha_id, ['id', 'name']) : null;

        return [
            'mes' => $inicio->format('Y-m'),
            'linha' => $linha ? ['id' => $linha->id, 'name' => $linha->name] : null,
            'dias' => $this->dias($inicio, $fim, $registros, $estudante->linha_id),
            ...$this->doMes($estudante, $inicio, $fim, $registros),
        ];
    }

    /**
     * Primeiro e ultimo dia do mes pedido (AAAA-MM), ou do mes corrente.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function limites(?string $mes): array
    {
        $inicio = $mes
            ? Carbon::createFromFormat('Y-m-d', $mes.'-01')->startOfDay()
            : HorarioLocal::hojeNaAplicacao()->startOfMonth();

        return [$inicio, $inicio->copy()->endOfMonth()->startOfDay()];
    }

    /**
     * Tudo o que decide a situacao dos dias, carregado de uma vez para o mes.
     *
     * @param  Collection<int, Estudante>  $estudantes
     * @return array{sem_operacao: Collection<int, DiaSemOperacao>, viagens: Collection<string, int>, presencas: Collection<string, int>, chamada: Collection<string, string>}
     */
    private function registros(Collection $estudantes, Carbon $inicio, Carbon $fim): array
    {
        $periodo = [$inicio->toDateString(), $fim->toDateString()];
        $ids = $estudantes->pluck('id');

        return [
            'sem_operacao' => DiaSemOperacao::query()
                ->whereBetween('data', $periodo)
                ->get(['data', 'linha_id', 'motivo']),
            'viagens' => Viagem::query()
                ->whereIn('linha_id', $estudantes->pluck('linha_id')->filter()->unique())
                ->whereBetween('data', $periodo)
                ->where('status', '!=', Viagem::CANCELADA)
                ->get(['linha_id', 'data'])
                ->map(fn (Viagem $viagem) => $viagem->linha_id.'|'.$viagem->data->toDateString())
                ->flip(),
            'presencas' => Presenca::query()
                ->join('viagens', 'viagens.id', '=', 'presencas.viagem_id')
                ->whereIn('presencas.estudante_id', $ids)
                ->whereBetween('viagens.data', $periodo)
                ->get(['presencas.estudante_id', 'viagens.data'])
                ->map(fn ($presenca) => $presenca->estudante_id.'|'.Carbon::parse($presenca->data)->toDateString())
                ->flip(),
            'chamada' => Frequencia::query()
                ->join('chamadas', 'chamadas.id', '=', 'frequencias.chamada_id')
                ->whereIn('frequencias.estudante_id', $ids)
                ->whereBetween('chamadas.data', $periodo)
                ->where('frequencias.situacao', '!=', Frequencia::PENDENTE)
                ->get(['frequencias.estudante_id', 'chamadas.data', 'frequencias.situacao'])
                ->mapWithKeys(fn ($frequencia) => [
                    $frequencia->estudante_id.'|'.Carbon::parse($frequencia->data)->toDateString() => $frequencia->situacao,
                ]),
        ];
    }

    /**
     * Cabecalho do diario: cada dia do mes, com o feriado e se houve viagem.
     *
     * @return list<array{data: string, dia_semana: int, feriado: string|null, com_viagem: bool}>
     */
    private function dias(Carbon $inicio, Carbon $fim, array $registros, ?int $linhaId): array
    {
        $dias = [];

        for ($dia = $inicio->copy(); $dia->lte($fim); $dia->addDay()) {
            $data = $dia->toDateString();

            $dias[] = [
                'data' => $data,
                'dia_semana' => $dia->dayOfWeek,
                'feriado' => $this->semOperacao($registros, $data, $linhaId)?->motivo,
                'com_viagem' => $linhaId !== null && $registros['viagens']->has($linhaId.'|'.$data),
            ];
        }

        return $dias;
    }

    /**
     * Situacao de cada dia do mes para um estudante, na ordem dos dias, e os
     * totais. O percentual so considera os dias em que ele devia embarcar.
     *
     * @return array{dias_semana: list<int>, situacoes: list<string>, totais: array<string, int|float|null>}
     */
    private function doMes(Estudante $estudante, Carbon $inicio, Carbon $fim, array $registros): array
    {
        $diasSemana = collect($estudante->days_of_week ?? [])
            ->map(fn ($dia) => (int) $dia)
            ->unique()
            ->sort()
            ->values()
            ->all();
        $hoje = HorarioLocal::hoje()->toDateString();
        $cadastro = $estudante->created_at?->copy()->setTimezone(HorarioLocal::fuso())->toDateString();
        $situacoes = [];

        for ($dia = $inicio->copy(); $dia->lte($fim); $dia->addDay()) {
            $situacoes[] = $this->situacao($estudante, $dia, $diasSemana, $hoje, $cadastro, $registros);
        }

        $contagem = array_count_values($situacoes);
        $presencas = $contagem[self::PRESENTE] ?? 0;
        $faltas = $contagem[self::FALTA] ?? 0;

        return [
            'dias_semana' => $diasSemana,
            'situacoes' => $situacoes,
            'totais' => [
                'presencas' => $presencas,
                'faltas' => $faltas,
                'justificadas' => $contagem[self::JUSTIFICADA] ?? 0,
                'percentual_presenca' => $presencas + $faltas > 0
                    ? round($presencas / ($presencas + $faltas) * 100, 1)
                    : null,
            ],
        ];
    }

    /**
     * @param  list<int>  $diasSemana
     */
    private function situacao(Estudante $estudante, Carbon $dia, array $diasSemana, string $hoje, ?string $cadastro, array $registros): string
    {
        $data = $dia->toDateString();
        $chave = $estudante->id.'|'.$data;
        $chamada = $registros['chamada'][$chave] ?? null;

        if ($data > $hoje) {
            return self::FUTURO;
        }

        if ($cadastro !== null && $data < $cadastro) {
            return self::ANTES;
        }

        // O que foi registrado vale mais que a regra: quem embarcou num dia que
        // normalmente nao usa conta presenca.
        if ($registros['presencas']->has($chave) || $chamada === Frequencia::PRESENTE) {
            return self::PRESENTE;
        }

        if ($chamada === Frequencia::JUSTIFICADA) {
            return self::JUSTIFICADA;
        }

        if ($chamada === Frequencia::FALTA) {
            return self::FALTA;
        }

        if ($this->semOperacao($registros, $data, $estudante->linha_id)) {
            return self::FERIADO;
        }

        if (! in_array($dia->dayOfWeek, $diasSemana, true)) {
            return self::NAO_USA;
        }

        if (! $estudante->linha_id || ! $registros['viagens']->has($estudante->linha_id.'|'.$data)) {
            return self::SEM_VIAGEM;
        }

        return $data === $hoje ? self::HOJE : self::FALTA;
    }

    private function semOperacao(array $registros, string $data, ?int $linhaId): ?DiaSemOperacao
    {
        return $registros['sem_operacao']->first(
            fn (DiaSemOperacao $dia) => $dia->data->toDateString() === $data
                && ($dia->linha_id === null || ($linhaId !== null && $dia->alcanca($linhaId))),
        );
    }
}
