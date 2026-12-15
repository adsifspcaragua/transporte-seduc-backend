<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Dias depois do fim do recadastro em que quem ainda nao tinha o
     * cronograma de aulas pode envia-lo. Zero: o cronograma vai ate o fim do
     * proprio recadastro, como os outros documentos.
     */
    public function up(): void
    {
        Schema::table('periodos_reecadastro', function (Blueprint $table) {
            $table->unsignedSmallInteger('prazo_cronograma_dias')->default(0)->after('data_fim');
        });
    }

    public function down(): void
    {
        Schema::table('periodos_reecadastro', function (Blueprint $table) {
            $table->dropColumn('prazo_cronograma_dias');
        });
    }
};
