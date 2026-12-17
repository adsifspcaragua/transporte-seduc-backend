<?php

use App\Models\CodigoAcesso;
use App\Models\CodigoVerificacao;
use App\Models\DesafioDispositivo;
use App\Models\Estudante;
use App\Models\TentativaPresenca;
use App\Services\Estudante\ContaEstudanteService;
use App\Services\Importacao\ImportacaoUnibus1;
use App\Services\Reecadastro\AusentesReecadastroService;
use App\Services\Viagem\CargaInicialPresenca;
use App\Services\Viagem\GeradorViagens;
use App\Support\HorarioLocal;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// As viagens tambem sao geradas sob demanda na leitura do QR; gerar antes so
// deixa a gestao ajustar (trocar van, cancelar) os proximos dias com folga.
Artisan::command('viagens:gerar {--dias=7 : Quantos dias a partir de hoje}', function (GeradorViagens $gerador) {
    $hoje = HorarioLocal::hoje();
    $ate = $hoje->copy()->addDays(max(0, (int) $this->option('dias')));
    $criadas = $gerador->gerar($hoje, $ate);
    $conflitos = $gerador->conflitos($hoje, $ate);

    $this->info("{$criadas} viagem(ns) criada(s) até {$ate->toDateString()}.");

    foreach ($conflitos as $conflito) {
        $this->warn("Conflito: van #{$conflito['veiculo_id']} em {$conflito['data']} nas viagens ".implode(' e ', $conflito['viagens']).'.');
    }
})->purpose('Gera as viagens datadas dos próximos dias a partir dos horários');

Artisan::command('presenca:carga-inicial {--vans : Cria uma van com QR para cada linha sem van}', function (CargaInicialPresenca $carga) {
    $situacao = $carga->executar((bool) $this->option('vans'));

    $this->table(
        ['Linha', 'Horários criados', 'Horários ativos', 'Van', 'Pontos'],
        array_map(fn (array $linha) => [
            $linha['linha'],
            $linha['horarios_criados'],
            $linha['horarios'],
            $linha['van'] ?? '-',
            $linha['pontos'],
        ], $situacao),
    );

    foreach ($situacao as $linha) {
        if ($linha['qr_url']) {
            $this->info("QR de {$linha['van']} (só aparece agora): {$linha['qr_url']}");
        }

        if (! $linha['van']) {
            $this->warn("{$linha['linha']}: sem van. Nenhum QR leva às viagens desta linha.");
        }

        if ($linha['pontos'] === 0) {
            $this->warn("{$linha['linha']}: sem ponto de embarque. As presenças vão para revisão manual.");
        }
    }
})->purpose('Prepara horários, viagens e (opcionalmente) vans para a presença por QR');

// Traz os dados do UNIBUS 1 (sistema anterior). Pode rodar de novo ate a troca:
// acha cada registro pela chave natural (CPF, nome da linha...), sem duplicar.
// Sem --gravar so simula: faz tudo, mostra o resultado e desfaz.
Artisan::command('unibus1:importar {--gravar : Grava de verdade e copia os arquivos} {--capacidade=44 : Capacidade das linhas criadas agora}', function (ImportacaoUnibus1 $importacao) {
    $gravar = (bool) $this->option('gravar');
    $resultado = $importacao->executar($gravar, max(1, (int) $this->option('capacidade')));

    $this->table(
        ['Item', 'Criados', 'Atualizados', 'Sem mudança', 'Ignorados'],
        collect($resultado['contagem'])->map(fn (array $total, string $item) => [
            $item,
            $total['criados'],
            $total['atualizados'],
            $total['sem_mudanca'],
            $total['ignorados'],
        ])->values()->all(),
    );

    if ($gravar) {
        $this->line("Arquivos: {$resultado['arquivos']['copiados']} copiado(s), {$resultado['arquivos']['ja_existiam']} já existia(m).");
    }

    foreach ($resultado['avisos'] as $aviso) {
        $this->warn($aviso);
    }

    $this->info($gravar
        ? 'Importação gravada.'
        : 'Simulação: nada foi gravado nem copiado. Rode com --gravar para importar.');
})->purpose('Importa linhas, instituições, estudantes e recadastros do UNIBUS 1');

// Todo estudante precisa do acesso ao portal. A aprovacao da inscricao ja cria;
// este comando cobre quem entrou antes (importados do UNIBUS 1). O convite fica
// separado porque so faz sentido mandar quando o sistema novo entrar em uso.
Artisan::command('estudantes:criar-contas {--gravar : Cria as contas de verdade} {--convite : Envia o link de definir a senha a todos os estudantes ativos com conta}', function (ContaEstudanteService $contas) {
    $gravar = (bool) $this->option('gravar');
    $convite = (bool) $this->option('convite');
    $total = ['criadas' => 0, 'ja_tinham' => 0, 'convites' => 0, 'convites_com_falha' => 0];
    $semConta = [];

    Estudante::where('situacao', 'Ativo')->orderBy('id')->each(function (Estudante $estudante) use ($contas, $gravar, $convite, &$total, &$semConta) {
        if ($estudante->user_id !== null) {
            $total['ja_tinham']++;

            if ($gravar && $convite) {
                $contas->reenviarConvite($estudante) ? $total['convites']++ : $total['convites_com_falha']++;
            }

            return;
        }

        $resultado = $gravar
            ? $contas->garantir(null, $estudante, $convite)
            : ['motivo' => $contas->impedimento($estudante), 'convite_enviado' => false];

        if ($resultado['motivo'] !== null) {
            $semConta[$resultado['motivo']][] = $estudante->id;

            return;
        }

        $total['criadas']++;

        if ($convite && $gravar) {
            $resultado['convite_enviado'] ? $total['convites']++ : $total['convites_com_falha']++;
        }
    });

    $this->table(['Item', 'Total'], [
        [$gravar ? 'Contas criadas' : 'Contas a criar', $total['criadas']],
        ['Estudantes que já tinham conta', $total['ja_tinham']],
        ['Links de senha enviados', $total['convites']],
        ['Links que não saíram', $total['convites_com_falha']],
    ]);

    foreach ($semConta as $motivo => $ids) {
        $this->warn('Sem conta ('.ContaEstudanteService::MOTIVOS[$motivo][1].'): estudantes '.implode(', ', $ids));
    }

    $this->info(match (true) {
        ! $gravar => 'Simulação: nada foi criado. Rode com --gravar para criar as contas.',
        $convite => 'Contas criadas e links enviados.',
        default => 'Contas criadas sem enviar e-mail. Na troca do sistema, rode com --gravar --convite.',
    });
})->purpose('Cria o acesso ao portal dos estudantes ativos que ainda não têm');

// Quem mandou o recadastro sem o cronograma e deixou o prazo extra vencer fica
// inativo ate mandar e a responsavel aprovar.
Artisan::command('recadastro:cronograma-vencido', function (AusentesReecadastroService $ausentes) {
    $this->info($ausentes->inativarCronogramaVencido().' estudante(s) inativado(s) por cronograma de aulas vencido.');
})->purpose('Inativa quem não mandou o cronograma de aulas até o fim do prazo extra');

Schedule::command('viagens:gerar')->dailyAt('00:10')->timezone(config('presenca.fuso'));
Schedule::command('recadastro:cronograma-vencido')->dailyAt('00:20')->timezone(config('presenca.fuso'));

// Codigos e desafios vencidos e, se houver prazo de retencao definido (D10),
// tentativas antigas de presenca.
Schedule::command('model:prune', [
    '--model' => [CodigoAcesso::class, CodigoVerificacao::class, DesafioDispositivo::class, TentativaPresenca::class],
])->dailyAt('03:00');
