<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('importacoes')) {
            Schema::create('importacoes', function (Blueprint $t) {
                $t->id();
                $t->foreignId('empresa_id')->constrained()->cascadeOnDelete();
                $t->foreignId('user_id')->nullable();
                $t->foreignId('embarcacao_id')->nullable();
                $t->string('arquivo', 191)->nullable();
                $t->string('titulo', 191)->nullable();
                $t->unsignedInteger('qtd_passagens')->default(0);
                $t->unsignedInteger('qtd_passageiros')->default(0);
                $t->decimal('total', 12, 2)->default(0);
                $t->json('passagem_ids')->nullable();
                $t->json('resumo')->nullable();
                $t->timestamps();
                $t->index(['empresa_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('importacoes');
    }
};
