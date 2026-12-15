<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bandeira de cartão (Visa, Master, Elo...) com a taxa cobrada pela
     * operadora/adquirente em cada tipo de operação - usada para deduzir a
     * tarifa bancária do valor recebido já no momento da venda no PDV.
     */
    public function up(): void
    {
        Schema::create('bandeiras_cartao', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('descricao');
            $table->decimal('taxa_credito', 5, 2)->default(0);
            $table->decimal('taxa_debito', 5, 2)->default(0);
            $table->decimal('taxa_pix', 5, 2)->default(0);
            $table->boolean('ativo')->default(true);
            $table->timestamps();
        });

        DB::statement('ALTER TABLE bandeiras_cartao ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE bandeiras_cartao FORCE ROW LEVEL SECURITY');

        DB::statement("
            CREATE POLICY tenant_isolation ON bandeiras_cartao
            USING (
                current_setting('app.is_super_admin', true) = 'true'
                OR empresa_id = NULLIF(current_setting('app.current_empresa_id', true), '')::bigint
            )
            WITH CHECK (
                current_setting('app.is_super_admin', true) = 'true'
                OR empresa_id = NULLIF(current_setting('app.current_empresa_id', true), '')::bigint
            )
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('bandeiras_cartao');
    }
};
