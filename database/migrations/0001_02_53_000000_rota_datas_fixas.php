<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rotas', function (Blueprint $t) {
            if (! Schema::hasColumn('rotas', 'datas_fixas')) $t->json('datas_fixas')->nullable();      // datas específicas (ISO) que substituem o padrão da semana
            if (! Schema::hasColumn('rotas', 'datas_fixas_ativo')) $t->boolean('datas_fixas_ativo')->default(false);
            if (! Schema::hasColumn('rotas', 'datas_fixas_auto')) $t->boolean('datas_fixas_auto')->default(false); // volta ao padrão sozinho depois da última data fixa
        });
    }

    public function down(): void
    {
        Schema::table('rotas', function (Blueprint $t) {
            foreach (['datas_fixas', 'datas_fixas_ativo', 'datas_fixas_auto'] as $c) {
                if (Schema::hasColumn('rotas', $c)) $t->dropColumn($c);
            }
        });
    }
};
