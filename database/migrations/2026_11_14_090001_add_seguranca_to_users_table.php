<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Verificacao em duas etapas por e-mail ou SMS. O celular da conta so vale
     * para SMS depois de confirmado com um codigo; `mfa_canal` nulo = desligada.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('telefone', 11)->nullable()->after('email');
            $table->dateTime('telefone_verificado_em')->nullable()->after('telefone');
            $table->string('mfa_canal', 10)->nullable()->after('password');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['telefone', 'telefone_verificado_em', 'mfa_canal']);
        });
    }
};
