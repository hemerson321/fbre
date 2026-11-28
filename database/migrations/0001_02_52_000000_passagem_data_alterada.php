<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('passagens', 'data_alterada')) {
            Schema::table('passagens', function (Blueprint $t) {
                $t->boolean('data_alterada')->default(false); // operador trocou a data da viagem (fora do padrão) — aparece na prestação
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('passagens', 'data_alterada')) {
            Schema::table('passagens', fn (Blueprint $t) => $t->dropColumn('data_alterada'));
        }
    }
};
