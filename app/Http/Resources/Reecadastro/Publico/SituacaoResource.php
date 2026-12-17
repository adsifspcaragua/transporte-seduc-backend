<?php

namespace App\Http\Resources\Reecadastro\Publico;

use App\Models\DocumentacaoReecadastro;
use App\Models\SolicitacaoReecadastro;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Situação do recadastro devolvida ao estudante que acessou pelo CPF.
 *
 * Traz apenas o necessário para a tela pública: o que já foi enviado, o que
 * ainda falta e se o envio está liberado.
 */
class SituacaoResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $periodoAberto = $this->periodo && $this->periodo->status === 'Aberto';
        $inscricao = $this->estudante?->inscricao;
        $instituicao = $inscricao?->inscricao_instituicao;

        return [
            'solicitacao_id' => $this->id,
            'token' => $this->access_token,
            'status' => $this->status,
            'observacoes' => $this->observacoes,
            // Quais campos do cadastro a responsável pediu para corrigir, com o
            // rótulo pronto: o motivo em texto diz o que houve, isto diz onde.
            'campos_pendentes' => collect($this->campos_pendentes ?? [])
                ->map(fn (string $campo) => [
                    'campo' => $campo,
                    'label' => SolicitacaoReecadastro::CAMPOS_CORRIGIVEIS[$campo] ?? $campo,
                ])
                ->values()
                ->all(),
            'pode_enviar' => ($periodoAberto || $this->atrasada()) && $this->aceitaEnvio(),
            // Inativo por nao ter concluido o recadastro: envia atrasado e volta
            // a ativo quando a responsavel aprovar.
            'atrasado' => $this->atrasada(),
            'prazo_matricula' => $this->prazo_matricula,
            'prazo_cronograma' => $this->prazo_cronograma,
            // Quem enviou o recadastro sem o cronograma pode manda-lo depois,
            // ate o prazo extra do periodo.
            'cronograma' => [
                'aguarda' => $this->aguardaCronograma(),
                'prazo_ate' => $this->periodo?->prazoCronogramaAte()?->toDateString(),
                'pode_enviar' => $this->recebeCronogramaNoPrazoExtra(),
            ],
            'enviada_em' => $this->enviada_em,
            'periodo' => [
                'id' => $this->periodo?->id,
                'referencia' => $this->periodo?->referencia,
                'data_inicio' => $this->periodo?->data_inicio?->toDateString(),
                'data_fim' => $this->periodo?->data_fim?->toDateString(),
                'prazo_cronograma_ate' => $this->periodo?->prazoCronogramaAte()?->toDateString(),
                'status' => $this->periodo?->status,
            ],
            'estudante' => [
                'id' => $this->estudante?->id,
                'name' => $this->estudante?->name,
                'email' => $this->estudante?->email,
                'phone' => $this->estudante?->phone,
                'address' => $this->estudante?->address,
            ],
            'cadastro' => [
                'name' => $inscricao?->name ?? $this->estudante?->name,
                'cpf' => $inscricao?->cpf ?? $this->estudante?->cpf,
                'rg' => $inscricao?->rg,
                'birth_date' => $inscricao?->birth_date,
                'father_name' => $inscricao?->father_name,
                'mother_name' => $inscricao?->mother_name,
                'phone' => $inscricao?->phone ?? $this->estudante?->phone,
                'email' => $inscricao?->email ?? $this->estudante?->email,
                'cep' => $inscricao?->cep,
                'address' => $inscricao?->address ?? $this->estudante?->address,
                'neighborhood' => $inscricao?->neighborhood,
                'complement' => $inscricao?->complement,
                'city' => $inscricao?->city,
                'number' => $inscricao?->number,
                'course' => $instituicao?->course,
                'semester' => $instituicao?->semester,
                'expected_completion' => $instituicao?->expected_completion,
                'instituicao_id' => $instituicao?->instituicao_id ?? $this->estudante?->instituicao_id,
                'shift' => $instituicao?->shift,
                'city_destination' => $instituicao?->city_destination,
                'used_transport' => $instituicao?->used_transport,
                'days_of_week' => $instituicao?->days_of_week ?? $this->estudante?->days_of_week,
                'has_scholarship' => $instituicao?->has_scholarship,
                'scholarship_type' => $instituicao?->scholarship_type,
            ],
            'documentos' => $this->documentosExigidos(),
        ];
    }

    /**
     * Lista os documentos do recadastro com a situação de cada um.
     *
     * @return array<int, array<string, mixed>>
     */
    private function documentosExigidos(): array
    {
        $enviados = $this->documentos;

        return collect(DocumentacaoReecadastro::TIPOS)
            ->map(function (string $label, string $tipo) use ($enviados) {
                $documento = $enviados->firstWhere('type', $tipo);

                return [
                    'type' => $tipo,
                    'label' => $label,
                    'aceita_prazo' => in_array($tipo, DocumentacaoReecadastro::TIPOS_COM_PRAZO, true),
                    'status' => $documento?->status,
                    'nome_original' => $documento?->nome_original,
                    'enviado_em' => $documento?->updated_at,
                    'pendente' => ! $documento || $documento->status === 'Rejeitado',
                    'observacoes' => $documento?->observacoes,
                ];
            })
            ->values()
            ->all();
    }
}
