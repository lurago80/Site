<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Copia todo o histórico comercial/financeiro/cadastral de uma empresa para
 * outra (ex.: Estância pausando, Dagda assumindo a operação), remapeando ids
 * e FKs tabela por tabela, na ordem de dependência.
 *
 * Explicitamente FORA do escopo (decisão de 2026-12-15, ver conversa com o
 * usuário):
 * - Tabelas fiscais: documentos_fiscais, documento_fiscal_itens,
 *   config_fiscal, certificados_digitais, numeracao_inutilizada.
 * - `users`: nunca cria/duplica usuário. Vendedores/atendentes desta base
 *   não têm login vinculado (confirmado pelo usuário); se algum registro
 *   tiver usuario_id preenchido mesmo assim, o comando AVISA e zera o
 *   campo na cópia, nunca duplica o usuário.
 *
 * `config_pagamento` e `config_whatsapp` SÃO copiados (confirmado pelo
 * usuário em 2026-12-15: o gateway de pagamento da Estância nunca chegou a
 * ser usado de verdade, risco aceito). Ambas têm unique(empresa_id) - se o
 * destino já tiver uma linha, o comando PULA com aviso (não sobrescreve).
 *
 * RLS: todo acesso a tabela tenant-scoped exige
 * `SET app.is_super_admin = 'true'` antes (senão o Postgres devolve 0
 * linhas silenciosamente - lição já vivida nesta mesma sessão).
 */
class CopiarDadosEmpresaCommand extends Command
{
    protected $signature = 'app:copiar-dados-empresa
        {origem : empresa_id de origem}
        {destino : empresa_id de destino}
        {--dry-run : roda tudo e sempre desfaz no final, só para conferir os números}';

    protected $description = 'Copia dados comerciais/financeiros/cadastrais de uma empresa para outra (exclui tabelas fiscais, users, config_pagamento e config_whatsapp)';

    /** @var array<string, array<int, int>> mapa [tabela][idAntigo] = idNovo */
    private array $mapaIds = [];

    /** @var array<string, int> contagem de linhas copiadas por tabela */
    private array $contagem = [];

    public function handle(): int
    {
        $origem = (int) $this->argument('origem');
        $destino = (int) $this->argument('destino');
        $dryRun = (bool) $this->option('dry-run');

        if ($origem === $destino) {
            $this->error('Origem e destino não podem ser a mesma empresa.');

            return self::FAILURE;
        }

        DB::beginTransaction();
        DB::statement("SET app.is_super_admin = 'true'");

        try {
            // Nível 0 - sem dependência de outra tabela tenant-scoped.
            $this->copiarTabela('fornecedores', $origem, $destino, []);
            $this->copiarTabela('clientes', $origem, $destino, []);
            $this->copiarTabela('formas_pagamento', $origem, $destino, []);
            $this->copiarTabela('grupos', $origem, $destino, []);
            $this->copiarTabela('plano_contas', $origem, $destino, []);
            $this->copiarTabela('bancos', $origem, $destino, []);
            $this->copiarTabela('bandeiras_cartao', $origem, $destino, []);
            $this->copiarTabela('cupons', $origem, $destino, []);
            $this->copiarTabela('descontos_pdv', $origem, $destino, []);
            $this->copiarTabela('caixas', $origem, $destino, []);
            $this->copiarTabela('frete_regras', $origem, $destino, []);
            $this->copiarTabelaUnicaPorEmpresa('config_pagamento', $origem, $destino);
            $this->copiarTabelaUnicaPorEmpresa('config_whatsapp', $origem, $destino);

            // Nível 1 - cadastros.
            $this->copiarTabela('produtos', $origem, $destino, [
                'fornecedor_id' => 'fornecedores',
                'grupo_id' => 'grupos',
                // cclasstrib_id / ccredpres_id: tabelas fiscais GLOBAIS
                // (tab_cclasstrib / tab_ccredpres), não são tenant-scoped,
                // não remapear.
            ]);
            $this->copiarTabela('vendedores', $origem, $destino, [], [
                'usuario_id' => 'vendedor com usuario_id preenchido (deveria ser sempre null nesta base) - login NÃO foi copiado, revise manualmente',
            ]);
            $this->copiarTabela('atendentes', $origem, $destino, [], [
                'usuario_id' => 'atendente com usuario_id preenchido (deveria ser sempre null nesta base) - login NÃO foi copiado, revise manualmente',
            ]);

            // Nível 2.
            $this->copiarTabela('agenda_visitacoes', $origem, $destino, [
                'produto_id' => 'produtos',
                'vendedor_id' => 'vendedores',
                'atendente_id' => 'atendentes',
            ]);
            $this->copiarTabela('produto_variacoes', $origem, $destino, [
                'produto_id' => 'produtos',
                'produto_vinculado_id' => 'produtos',
            ]);
            $this->copiarTabela('kit_componentes', $origem, $destino, [
                'kit_id' => 'produtos',
                'produto_id' => 'produtos',
            ]);
            $this->copiarTabela('indicacoes', $origem, $destino, []);
            $this->copiarTabela('fechamentos_mensais', $origem, $destino, []);
            $this->copiarTabela('transferencias_plano_contas', $origem, $destino, [
                'plano_conta_origem_id' => 'plano_contas',
                'plano_conta_destino_id' => 'plano_contas',
            ]);
            $this->copiarTabela('reservas_temporarias', $origem, $destino, [
                'agenda_visitacao_id' => 'agenda_visitacoes',
            ]);

            // Nível 3 - comercial.
            $this->copiarTabela('compras', $origem, $destino, [
                'fornecedor_id' => 'fornecedores',
            ], [
                // chave_acesso tem índice UNIQUE GLOBAL (não escopado por
                // empresa) - manter o mesmo valor na cópia violaria a
                // constraint, porque a linha original continua existindo.
                'chave_acesso' => 'compra com chave_acesso preenchida - zerada na cópia (índice único global, não dá pra duplicar o mesmo valor)',
            ]);
            $this->copiarTabela('contas_pagar', $origem, $destino, [
                'fornecedor_id' => 'fornecedores',
                'atendente_id' => 'atendentes',
                'vendedor_id' => 'vendedores',
                'plano_conta_id' => 'plano_contas',
                'banco_id' => 'bancos',
                'forma_pagamento_id' => 'formas_pagamento',
                'compra_id' => 'compras',
                'fechamento_mensal_id' => 'fechamentos_mensais',
            ]);
            $this->copiarTabela('itens_compra', $origem, $destino, [
                'compra_id' => 'compras',
                'produto_id' => 'produtos',
                'produto_variacao_id' => 'produto_variacoes',
            ]);
            $this->copiarTabela('vendas', $origem, $destino, [
                'cliente_id' => 'clientes',
                'vendedor_id' => 'vendedores',
                'atendente_id' => 'atendentes',
                'forma_pagamento_id' => 'formas_pagamento',
                'cupom_id' => 'cupons',
                'desconto_pdv_id' => 'descontos_pdv',
                'indicacao_id' => 'indicacoes',
                // check_in_usuario_id / cancelada_por_usuario_id: FK para
                // `users` GLOBAL - o humano que fez check-in/cancelou
                // continua sendo o mesmo, não remapear.
            ]);

            // Nível 4.
            $this->copiarTabela('itens_venda', $origem, $destino, [
                'venda_id' => 'vendas',
                'produto_id' => 'produtos',
                'produto_variacao_id' => 'produto_variacoes',
                'agenda_visitacao_id' => 'agenda_visitacoes',
            ]);
            $this->copiarTabela('contas_receber', $origem, $destino, [
                'cliente_id' => 'clientes',
                'plano_conta_id' => 'plano_contas',
                'banco_id' => 'bancos',
                'venda_id' => 'vendas',
                'fechamento_mensal_id' => 'fechamentos_mensais',
            ]);
            $this->copiarTabela('venda_pagamentos', $origem, $destino, [
                'venda_id' => 'vendas',
                'forma_pagamento_id' => 'formas_pagamento',
                'bandeira_cartao_id' => 'bandeiras_cartao',
            ]);
            $this->copiarTabela('cobrancas', $origem, $destino, [
                'venda_id' => 'vendas',
            ]);
            $this->copiarTabela('lancamentos_plano_contas', $origem, $destino, [
                'venda_id' => 'vendas',
                'compra_id' => 'compras',
                'plano_conta_id' => 'plano_contas',
                'transferencia_id' => 'transferencias_plano_contas',
            ]);
            $this->copiarTabela('ajustes_estoque', $origem, $destino, [
                'produto_id' => 'produtos',
                'produto_variacao_id' => 'produto_variacoes',
                // usuario_id: FK global para `users`, não remapear.
            ]);
            $this->copiarTabela('notificacoes', $origem, $destino, [
                'cliente_id' => 'clientes',
                'venda_id' => 'vendas',
            ]);
            $this->copiarTabela('alertas', $origem, $destino, [
                'venda_id' => 'vendas',
                // usuario_id: FK global para `users`, não remapear.
            ]);
            $this->copiarTabela('grava_banco', $origem, $destino, [
                'banco_id' => 'bancos',
                'conta_pagar_id' => 'contas_pagar',
                'conta_receber_id' => 'contas_receber',
                'forma_pagamento_id' => 'formas_pagamento',
            ]);
            $this->copiarTabela('inventario_snapshots', $origem, $destino, [
                'produto_id' => 'produtos',
                'produto_variacao_id' => 'produto_variacoes',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Erro durante a cópia, tudo desfeito: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('Resumo da cópia:');
        $totalLinhas = 0;
        $totalTabelas = 0;
        foreach ($this->contagem as $tabela => $qtd) {
            $this->line(sprintf('  %-28s %d linha(s)', $tabela, $qtd));
            $totalLinhas += $qtd;
            $totalTabelas++;
        }
        $this->newLine();
        $this->info("Total: {$totalLinhas} linha(s) em {$totalTabelas} tabela(s).");

        if ($dryRun) {
            DB::rollBack();
            $this->warn('--dry-run: nada foi gravado (rollback forçado).');

            return self::SUCCESS;
        }

        if (! $this->confirm('Confirmar e gravar definitivamente esta cópia?', false)) {
            DB::rollBack();
            $this->warn('Cancelado pelo usuário: rollback feito, nada foi gravado.');

            return self::SUCCESS;
        }

        DB::commit();
        $this->info('Cópia gravada com sucesso.');

        return self::SUCCESS;
    }

    /**
     * Para tabelas com unique(empresa_id) - 1 linha por empresa no máximo
     * (config_pagamento, config_whatsapp): copia só se o destino ainda não
     * tiver uma linha própria (não sobrescreve configuração já existente).
     */
    private function copiarTabelaUnicaPorEmpresa(string $tabela, int $origem, int $destino): void
    {
        $jaExiste = DB::table($tabela)->where('empresa_id', $destino)->exists();

        if ($jaExiste) {
            $this->warn("[{$tabela}] empresa destino (id={$destino}) já tem uma linha própria - PULADO, não sobrescrito.");
            $this->contagem[$tabela] = 0;

            return;
        }

        $this->copiarTabela($tabela, $origem, $destino, []);
    }

    /**
     * Copia todas as linhas de $tabela com empresa_id=$origem para linhas
     * novas com empresa_id=$destino, remapeando as colunas de $fkMap
     * (coluna => tabela referenciada, já deve ter sido copiada antes) e
     * zerando (com aviso) as colunas listadas em $colunasParaZerarComAviso
     * (coluna => mensagem de aviso) quando vierem preenchidas.
     *
     * @param  array<string, string>  $fkMap
     * @param  array<string, string>  $colunasParaZerarComAviso
     */
    private function copiarTabela(
        string $tabela,
        int $origem,
        int $destino,
        array $fkMap,
        array $colunasParaZerarComAviso = []
    ): void {
        $linhas = DB::table($tabela)->where('empresa_id', $origem)->orderBy('id')->get();

        $this->mapaIds[$tabela] = $this->mapaIds[$tabela] ?? [];
        $copiadas = 0;

        foreach ($linhas as $linha) {
            $dados = (array) $linha;
            $idAntigo = $dados['id'];
            unset($dados['id']);
            $dados['empresa_id'] = $destino;

            foreach ($fkMap as $coluna => $tabelaReferenciada) {
                if (! array_key_exists($coluna, $dados) || $dados[$coluna] === null) {
                    continue;
                }

                $idOriginal = $dados[$coluna];
                $novoId = $this->mapaIds[$tabelaReferenciada][$idOriginal] ?? null;

                if ($novoId === null) {
                    throw new \RuntimeException(
                        "Falha de integridade: {$tabela}.id={$idAntigo} aponta para {$tabelaReferenciada}.id={$idOriginal}, "
                        ."que não foi encontrado no mapa de ids copiados (tabela referenciada fora de ordem ou linha não copiada)."
                    );
                }

                $dados[$coluna] = $novoId;
            }

            foreach ($colunasParaZerarComAviso as $coluna => $mensagem) {
                if (array_key_exists($coluna, $dados) && $dados[$coluna] !== null) {
                    $this->warn("[{$tabela}#{$idAntigo}] {$mensagem} (valor original: {$dados[$coluna]})");
                    $dados[$coluna] = null;
                }
            }

            $novoId = DB::table($tabela)->insertGetId($dados);
            $this->mapaIds[$tabela][$idAntigo] = $novoId;
            $copiadas++;
        }

        $this->contagem[$tabela] = $copiadas;
        $this->line("Copiado {$tabela}: {$copiadas} linha(s).");
    }
}
