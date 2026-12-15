<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fechamento mensal: registra o resultado apurado (receitas - despesas) de um período e
     * trava esse período contra fechamento duplicado. Quando o resultado é positivo, gera as
     * contas a pagar de distribuição (contas_pagar.fechamento_mensal_id aponta de volta pra
     * cá) nas contas tipo='resultado' do plano de contas, proporcional ao percentual de cada uma.
     */
    public function up(): void
    {
        Schema::create('fechamentos_mensais', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('usuario_id')->constrained('users');
            $table->date('data_inicio');
            $table->date('data_fim');
            $table->decimal('total_receitas', 12, 2);
            $table->decimal('total_despesas', 12, 2);
            $table->decimal('resultado', 12, 2);
            $table->timestamps();
        });

        Schema::table('contas_pagar', function (Blueprint $table) {
            $table->foreignId('fechamento_mensal_id')->nullable()->after('compra_id')
                ->constrained('fechamentos_mensais')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('contas_pagar', function (Blueprint $table) {
            $table->dropConstrainedForeignId('fechamento_mensal_id');
        });

        Schema::dropIfExists('fechamentos_mensais');
    }
};
