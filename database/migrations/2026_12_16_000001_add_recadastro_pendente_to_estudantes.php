<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Quem nao conclui o recadastro fica inativo ate concluir.
     *
     * `estudantes.recadastro_pendente_id` guarda o periodo que o estudante deve:
     * enquanto preenchido, ele esta inativo por isso e ainda pode enviar o
     * recadastro atrasado. `cronograma_vencido_em` marca o recadastro cujo
     * prazo extra do cronograma ja venceu e ja foi tratado.
     */
    public function up(): void
    {
        Schema::table('estudantes', function (Blueprint $table) {
            $table->foreignId('recadastro_pendente_id')
                ->nullable()
                ->after('situacao')
                ->constrained('periodos_reecadastro')
                ->nullOnDelete();
        });

        Schema::table('solicitacoes_reecadastro', function (Blueprint $table) {
            $table->timestamp('cronograma_vencido_em')->nullable()->after('prazo_cronograma');
        });

        // A regra vale para os periodos fechados daqui em diante: quem estava
        // num periodo ja fechado (inclusive o importado do UNIBUS 1) continua
        // como esta.
        DB::table('solicitacoes_reecadastro')
            ->where('prazo_cronograma', true)
            ->whereIn('periodo_id', DB::table('periodos_reecadastro')->where('status', 'Fechado')->select('id'))
            ->update(['cronograma_vencido_em' => now()]);
    }

    public function down(): void
    {
        Schema::table('solicitacoes_reecadastro', function (Blueprint $table) {
            $table->dropColumn('cronograma_vencido_em');
        });

        Schema::table('estudantes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recadastro_pendente_id');
        });
    }
};
