<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Percentual de distribuição usado só nas contas tipo='resultado' (ex.: RESULTADO JUNIOR
     * 54%, RESULTADO EDUARDO 36%, RESULTADO FUNDO DE CAIXA 10%) - o fechamento mensal lê
     * esses percentuais pra saber quanto lançar em cada conta, em vez de ter os nomes/splits
     * fixos no código.
     */
    public function up(): void
    {
        Schema::table('plano_contas', function (Blueprint $table) {
            $table->decimal('percentual', 5, 2)->nullable()->after('tipo');
        });
    }

    public function down(): void
    {
        Schema::table('plano_contas', function (Blueprint $table) {
            $table->dropColumn('percentual');
        });
    }
};
