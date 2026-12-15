<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quando o resultado do período é negativo (prejuízo), o fechamento mensal lança uma
 * conta a receber "em_aberto" na conta de resultado 003.004 (RESULTADO FINAL), simétrico
 * à conta a pagar de distribuição de lucro (contas_pagar.fechamento_mensal_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contas_receber', function (Blueprint $table) {
            $table->foreignId('fechamento_mensal_id')->nullable()->after('venda_id')
                ->constrained('fechamentos_mensais')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('contas_receber', function (Blueprint $table) {
            $table->dropConstrainedForeignId('fechamento_mensal_id');
        });
    }
};
