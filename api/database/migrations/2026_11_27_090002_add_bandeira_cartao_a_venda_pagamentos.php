<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Com a bandeira informada (cartão ou Pix), guarda a tarifa deduzida e o
     * valor líquido que de fato entra pra empresa - sem isso o financeiro só
     * via o valor bruto da venda, sem saber quanto a maquininha reteve.
     */
    public function up(): void
    {
        Schema::table('venda_pagamentos', function (Blueprint $table) {
            $table->foreignId('bandeira_cartao_id')->nullable()->after('forma_pagamento_id')->constrained('bandeiras_cartao');
            $table->decimal('valor_tarifa', 10, 2)->nullable()->after('valor');
            $table->decimal('valor_liquido', 10, 2)->nullable()->after('valor_tarifa');
        });
    }

    public function down(): void
    {
        Schema::table('venda_pagamentos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bandeira_cartao_id');
            $table->dropColumn(['valor_tarifa', 'valor_liquido']);
        });
    }
};
