<?php

namespace App\Services\Auth;

use App\Jobs\EnviarSms;
use App\Mail\Seguranca\CodigoVerificacaoMail;
use App\Models\CodigoVerificacao;
use App\Models\User;
use App\Support\Contato;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Codigos de 6 digitos enviados ao e-mail ou celular de uma conta. Mesmas
 * regras do acesso por CPF (CodigoAcessoService): HMAC no banco, validade
 * curta, poucas tentativas, uso unico e limite de envios.
 */
class CodigoVerificacaoService
{
    public const VALIDADE_MINUTOS = 10;

    /** Pedir de novo logo em seguida nao gera outro envio. */
    public const INTERVALO_SEGUNDOS = 60;

    /** Protege a caixa de entrada e o celular de quem ja sabe a senha (ou o login). */
    private const MAXIMO_POR_HORA = 5;

    /** Com 6 digitos, poucas tentativas mantem adivinhar impraticavel. */
    private const MAXIMO_TENTATIVAS = 5;

    /**
     * Codigo ainda valido desta finalidade enviado ha menos de um minuto: quem
     * pede de novo recebe este, sem outro envio.
     */
    public function recente(User $user, string $finalidade): ?CodigoVerificacao
    {
        return CodigoVerificacao::where('user_id', $user->id)
            ->where('finalidade', $finalidade)
            ->whereNull('usado_em')
            ->where('expira_em', '>', now())
            ->where('created_at', '>', now()->subSeconds(self::INTERVALO_SEGUNDOS))
            ->latest('id')
            ->first();
    }

    public function excedeuLimite(User $user, string $finalidade): bool
    {
        return CodigoVerificacao::where('user_id', $user->id)
            ->where('finalidade', $finalidade)
            ->where('created_at', '>=', now()->subHour())
            ->count() >= self::MAXIMO_POR_HORA;
    }

    /**
     * Gera e envia um codigo novo, invalidando os pendentes da mesma
     * finalidade. Quem chama confere antes `recente` e `excedeuLimite`.
     *
     * @param  string  $destino  E-mail, ou celular so com digitos.
     * @param  array<string, mixed>  $contexto
     */
    public function emitir(User $user, string $finalidade, string $canal, string $destino, array $contexto = []): CodigoVerificacao
    {
        $codigo = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);

        CodigoVerificacao::where('user_id', $user->id)
            ->where('finalidade', $finalidade)
            ->whereNull('usado_em')
            ->update(['usado_em' => now()]);

        $registro = new CodigoVerificacao([
            'user_id' => $user->id,
            'finalidade' => $finalidade,
            'canal' => $canal,
            'destino' => $destino,
            'contexto' => $contexto ?: null,
            'expira_em' => now()->addMinutes(self::VALIDADE_MINUTOS),
        ]);
        $registro->public_id = (string) Str::uuid();
        $registro->codigo_hash = $this->hash($registro->public_id, $codigo);
        $registro->save();

        $enviar = function () use ($canal, $destino, $codigo, $finalidade) {
            if ($canal === CodigoVerificacao::SMS) {
                EnviarSms::dispatch($destino, $this->mensagemSms($codigo, $finalidade));
            } else {
                Mail::to($destino)->queue(new CodigoVerificacaoMail($codigo, $finalidade, self::VALIDADE_MINUTOS));
            }
        };
        if (in_array($finalidade, [CodigoVerificacao::ALTERAR_EMAIL, CodigoVerificacao::ALTERAR_TELEFONE], true)) {
            DB::afterCommit($enviar);
        } else {
            $enviar();
        }

        return $registro;
    }

    /**
     * O ultimo codigo pendente da finalidade, para os fluxos em que o cliente
     * nao guarda um id (ativar a verificacao, redefinir a senha).
     */
    public function pendente(User $user, string $finalidade): ?CodigoVerificacao
    {
        return CodigoVerificacao::where('user_id', $user->id)
            ->where('finalidade', $finalidade)
            ->whereNull('usado_em')
            ->where('expira_em', '>', now())
            ->latest('id')
            ->first();
    }

    /**
     * Consome o codigo. Cada erro gasta uma tentativa, e o acerto o invalida.
     */
    public function confirmar(CodigoVerificacao $registro, string $codigo): bool
    {
        if (! $registro->pendente()) {
            return false;
        }

        // Condicional no banco: requisicoes simultaneas nao furam o limite.
        $contada = CodigoVerificacao::whereKey($registro->id)
            ->where('tentativas', '<', self::MAXIMO_TENTATIVAS)
            ->increment('tentativas');

        if ($contada === 0 || ! hash_equals($registro->codigo_hash, $this->hash($registro->public_id, $codigo))) {
            return false;
        }

        return CodigoVerificacao::whereKey($registro->id)->whereNull('usado_em')->update(['usado_em' => now()]) === 1;
    }

    /**
     * Confere uma alteração de contato sob o bloqueio da conta. O perfil
     * consome os códigos juntos quando todas as verificações são bem-sucedidas.
     */
    public function verificar(CodigoVerificacao $registro, string $codigo): bool
    {
        if (! $registro->pendente() || $registro->tentativas >= self::MAXIMO_TENTATIVAS) {
            return false;
        }
        if (hash_equals($registro->codigo_hash, $this->hash($registro->public_id, $codigo))) {
            return true;
        }
        $registro->increment('tentativas');

        return false;
    }

    /**
     * Os dados que o cliente mostra ao pedir o codigo.
     *
     * @return array{canal: string, destino_mascarado: string, validade_minutos: int, reenvio_em_segundos: int}
     */
    public function resumo(CodigoVerificacao $registro): array
    {
        return [
            'canal' => $registro->canal,
            'destino_mascarado' => $registro->canal === CodigoVerificacao::SMS
                ? Contato::mascararCelular($registro->destino)
                : Contato::mascararEmail($registro->destino),
            'validade_minutos' => self::VALIDADE_MINUTOS,
            'reenvio_em_segundos' => self::INTERVALO_SEGUNDOS,
        ];
    }

    /**
     * O codigo vem primeiro (os celulares sugerem preenche-lo). A ultima linha
     * no formato "@dominio #codigo" deixa o navegador preencher sozinho
     * (WebOTP), quando o endereco do frontend esta configurado.
     */
    private function mensagemSms(string $codigo, string $finalidade): string
    {
        $acao = match ($finalidade) {
            CodigoVerificacao::ALTERAR_TELEFONE => 'confirmar seu novo telefone',
            CodigoVerificacao::REDEFINIR_SENHA => 'redefinir sua senha',
            CodigoVerificacao::ATIVAR_MFA => 'ativar a verificação em duas etapas',
            default => 'entrar no sistema',
        };
        $mensagem = "{$codigo} é seu código do Transporte Universitário para {$acao}. Vale ".self::VALIDADE_MINUTOS.' min. Não compartilhe.';
        $dominio = parse_url((string) config('app.frontend_url'), PHP_URL_HOST);

        return $dominio ? "{$mensagem}\n\n@{$dominio} #{$codigo}" : $mensagem;
    }

    /**
     * Com 6 digitos, um SHA-256 puro se quebraria por forca bruta quem lesse o
     * banco; o HMAC depende tambem da chave da aplicacao.
     */
    private function hash(string $publicId, string $codigo): string
    {
        return hash_hmac('sha256', "{$publicId}|{$codigo}", (string) config('app.key'));
    }
}
