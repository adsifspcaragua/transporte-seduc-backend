<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * O prazo extra do cronograma de aulas passa a ser uma data, escolhida pela
     * responsavel, em vez de dias depois do fim do recadastro. Vazio: o
     * cronograma vai ate o fim do recadastro, como os outros documentos. Os
     * periodos que ja tinham dias ganham a data equivalente.
     */
    public function up(): void
    {
        Schema::table('periodos_reecadastro', function (Blueprint $table) {
            $table->date('cronograma_ate')->nullable()->after('data_fim');
        });

        DB::table('periodos_reecadastro')
            ->where('prazo_cronograma_dias', '>', 0)
            ->get(['id', 'data_fim', 'prazo_cronograma_dias'])
            ->each(fn ($periodo) => DB::table('periodos_reecadastro')
                ->where('id', $periodo->id)
                ->update([
                    'cronograma_ate' => Carbon::parse($periodo->data_fim)
                        ->addDays($periodo->prazo_cronograma_dias)
                        ->toDateString(),
                ]));

        Schema::table('periodos_reecadastro', function (Blueprint $table) {
            $table->dropColumn('prazo_cronograma_dias');
        });
    }

    public function down(): void
    {
        Schema::table('periodos_reecadastro', function (Blueprint $table) {
            $table->unsignedSmallInteger('prazo_cronograma_dias')->default(0)->after('data_fim');
        });

        DB::table('periodos_reecadastro')
            ->whereNotNull('cronograma_ate')
            ->get(['id', 'data_fim', 'cronograma_ate'])
            ->each(fn ($periodo) => DB::table('periodos_reecadastro')
                ->where('id', $periodo->id)
                ->update([
                    'prazo_cronograma_dias' => max(0, (int) Carbon::parse($periodo->data_fim)
                        ->diffInDays(Carbon::parse($periodo->cronograma_ate))),
                ]));

        Schema::table('periodos_reecadastro', function (Blueprint $table) {
            $table->dropColumn('cronograma_ate');
        });
    }
};
