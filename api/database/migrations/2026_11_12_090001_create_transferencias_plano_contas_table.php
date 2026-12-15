<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transferência manual de valor entre duas contas do plano de contas, com histórico.
 * Cada transferência gera dois lançamentos em lancamentos_plano_contas (saída na conta
 * origem, entrada na conta destino), ligados de volta por transferencia_id, para que
 * apareçam no balancete normalmente e possam ser identificados/desfeitos depois.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transferencias_plano_contas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('usuario_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('plano_conta_origem_id')->constrained('plano_contas')->cascadeOnDelete();
            $table->foreignId('plano_conta_destino_id')->constrained('plano_contas')->cascadeOnDelete();
            $table->decimal('valor', 15, 2);
            $table->date('data');
            $table->string('historico');
            $table->timestamps();
        });

        Schema::table('lancamentos_plano_contas', function (Blueprint $table) {
            $table->foreignId('transferencia_id')->nullable()->after('compra_id')
                ->constrained('transferencias_plano_contas')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('lancamentos_plano_contas', function (Blueprint $table) {
            $table->dropConstrainedForeignId('transferencia_id');
        });

        Schema::dropIfExists('transferencias_plano_contas');
    }
};
