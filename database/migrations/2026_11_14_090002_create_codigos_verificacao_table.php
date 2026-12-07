<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Codigos de 6 digitos enviados por e-mail ou SMS a uma conta: entrar com
     * verificacao em duas etapas, ativa-la e redefinir a senha. Fica so o HMAC
     * do codigo. `public_id` e o que sai para o cliente (o desafio do login).
     */
    public function up(): void
    {
        Schema::create('codigos_verificacao', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('finalidade', 20);
            $table->string('canal', 10);
            $table->string('destino');
            $table->char('codigo_hash', 64);
            $table->unsignedTinyInteger('tentativas')->default(0);
            $table->json('contexto')->nullable();
            $table->dateTime('expira_em');
            $table->dateTime('usado_em')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'finalidade', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('codigos_verificacao');
    }
};
