<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $normalized = "NULLIF(REPLACE(REPLACE(cpf, '.', ''), '-', ''), '')";
        $duplicates = DB::table('users')
            ->selectRaw("$normalized as cpf_normalizado")
            ->whereRaw("$normalized IS NOT NULL")
            ->groupBy('cpf_normalizado')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($duplicates) {
            throw new RuntimeException('Corrija os CPFs duplicados na tabela users antes de aplicar o índice único.');
        }

        Schema::table('users', function (Blueprint $table) use ($normalized) {
            $table->string('cpf_normalizado', 255)
                ->nullable()
                ->virtualAs($normalized);
            $table->unique('cpf_normalizado');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['cpf_normalizado']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('cpf_normalizado');
        });
    }
};
