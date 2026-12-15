<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Novo tipo "resultado" no plano de contas: a distribuição do lucro do mês entre os
     * sócios e o fundo de caixa (contas RESULTADO JUNIOR/EDUARDO/FUNDO DE CAIXA). É um
     * lançamento de saída de dinheiro (por isso usa ContaPagar, igual despesa), mas fica
     * fora do DRE (relatorioResultado só olha tipo='despesa') e aparece em seção própria
     * no balancete - não é custo operacional, é só pra onde o lucro já apurado foi.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE plano_contas DROP CONSTRAINT IF EXISTS plano_contas_tipo_check");
        DB::statement("ALTER TABLE plano_contas ADD CONSTRAINT plano_contas_tipo_check CHECK (tipo IN ('receita', 'despesa', 'resultado'))");
    }

    public function down(): void
    {
        DB::statement("UPDATE plano_contas SET tipo = 'despesa' WHERE tipo = 'resultado'");
        DB::statement("ALTER TABLE plano_contas DROP CONSTRAINT IF EXISTS plano_contas_tipo_check");
        DB::statement("ALTER TABLE plano_contas ADD CONSTRAINT plano_contas_tipo_check CHECK (tipo IN ('receita', 'despesa'))");
    }
};
