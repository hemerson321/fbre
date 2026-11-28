<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('auto_links')) {
            Schema::create('auto_links', function (Blueprint $t) {
                $t->id();
                $t->foreignId('empresa_id')->constrained()->cascadeOnDelete();
                $t->string('token', 40)->unique();
                $t->foreignId('conversa_id')->nullable();
                $t->foreignId('whatsapp_conexao_id')->nullable();
                $t->string('cliente_telefone', 30)->nullable();
                $t->string('cliente_nome', 120)->nullable();
                $t->string('pix_tipo', 12)->default('dinamico'); // dinamico | estatico
                $t->string('status', 20)->default('enviado');     // enviado|cadastro|aguardando|pago|expirado|cancelado
                $t->json('dados')->nullable();                    // venda preenchida pelo cliente
                $t->foreignId('passagem_id')->nullable();
                $t->foreignId('cobranca_id')->nullable();
                $t->foreignId('criado_por')->nullable();
                $t->timestamp('expira_em')->nullable();
                $t->timestamps();
                $t->index(['empresa_id', 'status']);
                $t->index(['conversa_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('auto_links');
    }
};
