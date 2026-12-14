<?php

namespace Tests\Feature;

use App\Models\Atendente;
use App\Models\Banco;
use App\Models\Caixa;
use App\Models\Cliente;
use App\Models\ContaPagar;
use App\Models\ContaReceber;
use App\Models\Empresa;
use App\Models\FormaPagamento;
use App\Models\Fornecedor;
use App\Models\GravaBanco;
use App\Models\Grupo;
use App\Models\Plano;
use App\Models\PlanoContas;
use App\Models\Produto;
use App\Models\User;
use App\Models\Vendedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenantContext;
use Tests\TestCase;

/**
 * Módulo financeiro expandido (Escopo v2, decisão de 2026-07-21):
 * grupos de produto, plano de contas, bancos/extrato e controle de
 * caixa físico do PDV (abertura, fechamento, sangria, suprimento).
 */
class FinanceiroExpandidoTest extends TestCase
{
    use InteractsWithTenantContext, RefreshDatabase;

    private Empresa $empresa;

    private User $admin;

    private User $atendente;

    private User $caixa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->asSuperAdmin();
        $plano = Plano::create(['nome' => 'Completo', 'valor_mensal' => 299.90]);

        $this->empresa = Empresa::create([
            'razao_social' => 'Empresa Financeiro Teste', 'cnpj' => '55.555.555/0001-55',
            'slug' => 'financeiro-teste', 'plano_id' => $plano->id, 'status' => 'ativa',
        ]);

        $this->admin = User::create([
            'name' => 'Admin Teste', 'email' => 'admin@financeiro-teste.com',
            'password' => bcrypt('senha-teste'), 'empresa_id' => $this->empresa->id, 'perfil' => 'admin',
        ]);

        $this->atendente = User::create([
            'name' => 'Atendente Teste', 'email' => 'atendente@financeiro-teste.com',
            'password' => bcrypt('senha-teste'), 'empresa_id' => $this->empresa->id, 'perfil' => 'atendente',
        ]);

        $this->caixa = User::create([
            'name' => 'Caixa Teste', 'email' => 'caixa@financeiro-teste.com',
            'password' => bcrypt('senha-teste'), 'empresa_id' => $this->empresa->id, 'perfil' => 'caixa',
        ]);

        $this->asEmpresa($this->empresa->id);
    }

    // ---- Grupo ----

    public function test_admin_cadastra_grupo_de_produto(): void
    {
        $response = $this->actingAs($this->admin)->postJson("/dashboard/{$this->empresa->slug}/grupos", [
            'nome' => 'Bebidas',
        ]);

        $response->assertCreated()->assertJsonPath('nome', 'Bebidas');
    }

    public function test_atendente_nao_pode_cadastrar_grupo(): void
    {
        $response = $this->actingAs($this->atendente)->postJson("/dashboard/{$this->empresa->slug}/grupos", [
            'nome' => 'Bebidas',
        ]);

        $response->assertStatus(403);
    }

    public function test_relatorio_de_grupos_soma_valor_de_estoque(): void
    {
        $grupo = Grupo::create(['empresa_id' => $this->empresa->id, 'nome' => 'Chopps', 'ativo' => true]);
        Produto::create([
            'empresa_id' => $this->empresa->id, 'grupo_id' => $grupo->id, 'nome' => 'Chopp IPA',
            'tipo' => 'fisico', 'preco_venda' => 20, 'preco_custo' => 10, 'estoque_atual' => 5,
        ]);
        Produto::create([
            'empresa_id' => $this->empresa->id, 'grupo_id' => $grupo->id, 'nome' => 'Chopp Pilsen',
            'tipo' => 'fisico', 'preco_venda' => 18, 'preco_custo' => 8, 'estoque_atual' => 10,
        ]);

        $response = $this->actingAs($this->admin)->getJson("/dashboard/{$this->empresa->slug}/grupos-relatorio");

        $response->assertOk();
        $dados = collect($response->json())->firstWhere('nome', 'Chopps');
        $this->assertSame(2, $dados['produtos_count']);
        $this->assertEquals(130.0, $dados['valor_estoque']); // 10*5 + 8*10
    }

    // ---- Plano de contas ----

    public function test_admin_cadastra_plano_de_contas(): void
    {
        $response = $this->actingAs($this->admin)->postJson("/dashboard/{$this->empresa->slug}/plano-contas", [
            'codigo' => '1.1', 'nome' => 'Fornecedores', 'tipo' => 'despesa',
        ]);

        $response->assertCreated()->assertJsonPath('nome', 'Fornecedores');
    }

    public function test_relatorio_plano_de_contas_soma_contas_a_pagar_vinculadas(): void
    {
        $planoConta = PlanoContas::create([
            'empresa_id' => $this->empresa->id, 'codigo' => '1.1', 'nome' => 'Fornecedores', 'tipo' => 'despesa', 'ativo' => true,
        ]);
        $fornecedor = Fornecedor::create(['empresa_id' => $this->empresa->id, 'razao_social' => 'Fornecedor Teste']);

        ContaPagar::create([
            'empresa_id' => $this->empresa->id, 'fornecedor_id' => $fornecedor->id, 'plano_conta_id' => $planoConta->id,
            'valor' => 100, 'vencimento' => now(), 'status' => 'em_aberto',
        ]);
        ContaPagar::create([
            'empresa_id' => $this->empresa->id, 'fornecedor_id' => $fornecedor->id, 'plano_conta_id' => $planoConta->id,
            'valor' => 50, 'vencimento' => now(), 'status' => 'pago',
        ]);

        $response = $this->actingAs($this->admin)->getJson("/dashboard/{$this->empresa->slug}/plano-contas-relatorio");

        $response->assertOk();
        $dados = collect($response->json())->firstWhere('nome', 'Fornecedores');
        $this->assertEquals(150.0, $dados['total']);
        $this->assertEquals(50.0, $dados['total_pago']);
        $this->assertEquals(100.0, $dados['total_em_aberto']);
    }

    // ---- Banco / extrato ----

    public function test_admin_cadastra_banco(): void
    {
        $response = $this->actingAs($this->admin)->postJson("/dashboard/{$this->empresa->slug}/bancos", [
            'nome' => 'Banco Teste - Conta Movimento', 'tipo_conta' => 'corrente', 'saldo_inicial' => 1000,
        ]);

        $response->assertCreated()->assertJsonPath('nome', 'Banco Teste - Conta Movimento');
    }

    public function test_marcar_conta_a_pagar_paga_com_banco_lanca_movimento_bancario(): void
    {
        $banco = Banco::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Banco Teste', 'tipo_conta' => 'corrente',
            'saldo_inicial' => 500, 'ativo' => true,
        ]);
        $fornecedor = Fornecedor::create(['empresa_id' => $this->empresa->id, 'razao_social' => 'Fornecedor Teste']);
        $conta = ContaPagar::create([
            'empresa_id' => $this->empresa->id, 'fornecedor_id' => $fornecedor->id,
            'valor' => 200, 'vencimento' => now(), 'status' => 'em_aberto',
        ]);

        $response = $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/contas-pagar/{$conta->id}/pagar", ['banco_id' => $banco->id]);

        $response->assertOk()->assertJsonPath('status', 'pago');
        $this->assertSame(1, GravaBanco::where('banco_id', $banco->id)->where('tipo', 'debito')->count());
        $this->assertNotNull($conta->fresh()->pago_em);
    }

    public function test_pagar_sem_informar_banco_usa_o_caixa_geral_da_empresa(): void
    {
        $fornecedor = Fornecedor::create(['empresa_id' => $this->empresa->id, 'razao_social' => 'Fornecedor Teste']);
        $conta = ContaPagar::create([
            'empresa_id' => $this->empresa->id, 'fornecedor_id' => $fornecedor->id,
            'valor' => 150, 'vencimento' => now(), 'status' => 'em_aberto',
        ]);

        $response = $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/contas-pagar/{$conta->id}/pagar", []);

        $response->assertOk()->assertJsonPath('status', 'pago');

        $caixa = Banco::where('empresa_id', $this->empresa->id)->where('eh_caixa_geral', true)->first();
        $this->assertNotNull($caixa, 'Caixa (dinheiro) deveria ter sido criado automaticamente.');
        $this->assertSame(1, GravaBanco::where('banco_id', $caixa->id)->where('conta_pagar_id', $conta->id)->count());
    }

    public function test_pagamento_parcial_mantem_conta_parcial_ate_quitar(): void
    {
        $fornecedor = Fornecedor::create(['empresa_id' => $this->empresa->id, 'razao_social' => 'Fornecedor Teste']);
        $conta = ContaPagar::create([
            'empresa_id' => $this->empresa->id, 'fornecedor_id' => $fornecedor->id,
            'valor' => 300, 'vencimento' => now(), 'status' => 'em_aberto',
        ]);

        $primeira = $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/contas-pagar/{$conta->id}/pagar", ['valor' => 100]);
        $primeira->assertOk()->assertJsonPath('status', 'parcial');
        $this->assertNull($conta->fresh()->pago_em);

        $excesso = $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/contas-pagar/{$conta->id}/pagar", ['valor' => 500]);
        $excesso->assertStatus(422);

        $segunda = $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/contas-pagar/{$conta->id}/pagar", ['valor' => 200]);
        $segunda->assertOk()->assertJsonPath('status', 'pago');
        $this->assertNotNull($conta->fresh()->pago_em);
        $this->assertEquals(300.0, (float) GravaBanco::where('conta_pagar_id', $conta->id)->sum('valor'));
    }

    public function test_nao_permite_pagar_duas_vezes_a_mesma_conta_a_pagar(): void
    {
        $banco = Banco::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Banco Teste', 'tipo_conta' => 'corrente',
            'saldo_inicial' => 500, 'ativo' => true,
        ]);
        $fornecedor = Fornecedor::create(['empresa_id' => $this->empresa->id, 'razao_social' => 'Fornecedor Teste']);
        $conta = ContaPagar::create([
            'empresa_id' => $this->empresa->id, 'fornecedor_id' => $fornecedor->id,
            'valor' => 200, 'vencimento' => now(), 'status' => 'em_aberto',
        ]);

        $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/contas-pagar/{$conta->id}/pagar", ['banco_id' => $banco->id])
            ->assertOk();

        $response = $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/contas-pagar/{$conta->id}/pagar", ['banco_id' => $banco->id]);

        $response->assertStatus(422);
        $this->assertSame(1, GravaBanco::where('banco_id', $banco->id)->where('tipo', 'debito')->count());
    }

    public function test_estorna_baixa_de_conta_a_pagar_e_remove_movimento_bancario(): void
    {
        $banco = Banco::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Banco Teste', 'tipo_conta' => 'corrente',
            'saldo_inicial' => 500, 'ativo' => true,
        ]);
        $fornecedor = Fornecedor::create(['empresa_id' => $this->empresa->id, 'razao_social' => 'Fornecedor Teste']);
        $conta = ContaPagar::create([
            'empresa_id' => $this->empresa->id, 'fornecedor_id' => $fornecedor->id,
            'valor' => 200, 'vencimento' => now(), 'status' => 'em_aberto',
        ]);

        $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/contas-pagar/{$conta->id}/pagar", ['banco_id' => $banco->id])
            ->assertOk();

        $response = $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/contas-pagar/{$conta->id}/estornar");

        $response->assertOk()->assertJsonPath('status', 'em_aberto');
        $this->assertNull($conta->fresh()->pago_em);
        $this->assertSame(0, GravaBanco::where('conta_pagar_id', $conta->id)->count());
    }

    public function test_contas_a_pagar_vencidas_viram_atrasadas_ao_listar(): void
    {
        $fornecedor = Fornecedor::create(['empresa_id' => $this->empresa->id, 'razao_social' => 'Fornecedor Teste']);
        $conta = ContaPagar::create([
            'empresa_id' => $this->empresa->id, 'fornecedor_id' => $fornecedor->id,
            'valor' => 100, 'vencimento' => now()->subDays(3), 'status' => 'em_aberto',
        ]);

        $this->actingAs($this->admin)->getJson("/dashboard/{$this->empresa->slug}/contas-pagar")->assertOk();

        $this->assertSame('atrasado', $conta->fresh()->status);
    }

    public function test_criar_conta_a_pagar_sem_repetir_lanca_uma_unica_conta(): void
    {
        $resposta = $this->actingAs($this->admin)->postJson("/dashboard/{$this->empresa->slug}/contas-pagar", [
            'historico' => 'Aluguel', 'valor' => 1000, 'vencimento' => '2026-12-10',
        ])->assertCreated();

        $this->assertSame(1, ContaPagar::count());
        $resposta->assertJsonPath('historico', 'Aluguel');
        $resposta->assertJsonPath('vencimento', '2026-12-10T00:00:00.000000Z');
    }

    /** Conta anual lançada de uma vez em 12 parcelas mensais, vencimento incrementando mês a mês. */
    public function test_criar_conta_a_pagar_repetida_lanca_todas_as_parcelas_mensais(): void
    {
        $resposta = $this->actingAs($this->admin)->postJson("/dashboard/{$this->empresa->slug}/contas-pagar", [
            'historico' => 'Seguro anual', 'valor' => 120, 'vencimento' => '2026-01-10',
            'repetir_quantidade' => 12, 'repetir_intervalo' => 'mensal',
        ])->assertCreated();

        $this->assertSame(12, ContaPagar::count());
        $resposta->assertJsonCount(12);
        $resposta->assertJsonPath('0.vencimento', '2026-01-10T00:00:00.000000Z');
        $resposta->assertJsonPath('0.historico', 'Seguro anual (parcela 1/12)');
        $resposta->assertJsonPath('1.vencimento', '2026-02-10T00:00:00.000000Z');
        $resposta->assertJsonPath('11.vencimento', '2026-12-10T00:00:00.000000Z');
        $resposta->assertJsonPath('11.historico', 'Seguro anual (parcela 12/12)');

        foreach (ContaPagar::all() as $conta) {
            $this->assertEquals(120.0, (float) $conta->valor);
            $this->assertSame('em_aberto', $conta->status);
        }
    }

    /** Vencimento dia 31 não deve "estourar" pro mês seguinte ao repetir mensalmente (NoOverflow). */
    public function test_criar_conta_a_pagar_repetida_no_dia_31_nao_pula_mes_em_fevereiro(): void
    {
        $resposta = $this->actingAs($this->admin)->postJson("/dashboard/{$this->empresa->slug}/contas-pagar", [
            'valor' => 50, 'vencimento' => '2026-01-31',
            'repetir_quantidade' => 3, 'repetir_intervalo' => 'mensal',
        ])->assertCreated();

        $resposta->assertJsonPath('0.vencimento', '2026-01-31T00:00:00.000000Z');
        $resposta->assertJsonPath('1.vencimento', '2026-02-28T00:00:00.000000Z'); // fevereiro não tem 31, cai no último dia
        $resposta->assertJsonPath('2.vencimento', '2026-03-31T00:00:00.000000Z');
    }

    /** Conta a pagar pode ser lançada para um atendente, não só para um fornecedor. */
    public function test_criar_conta_a_pagar_para_atendente(): void
    {
        $atendente = Atendente::create(['empresa_id' => $this->empresa->id, 'nome' => 'João Atendente']);

        $resposta = $this->actingAs($this->admin)->postJson("/dashboard/{$this->empresa->slug}/contas-pagar", [
            'atendente_id' => $atendente->id, 'historico' => 'Adiantamento', 'valor' => 100, 'vencimento' => '2026-12-10',
        ])->assertCreated();

        $resposta->assertJsonPath('atendente_id', $atendente->id);
        $this->assertSame($atendente->id, ContaPagar::first()->atendente_id);
    }

    /** Conta a pagar pode ser lançada para um vendedor (ex.: comissão). */
    public function test_criar_conta_a_pagar_para_vendedor(): void
    {
        $vendedor = Vendedor::create(['empresa_id' => $this->empresa->id, 'nome' => 'Maria Vendedora']);

        $resposta = $this->actingAs($this->admin)->postJson("/dashboard/{$this->empresa->slug}/contas-pagar", [
            'vendedor_id' => $vendedor->id, 'historico' => 'Comissão', 'valor' => 250, 'vencimento' => '2026-12-10',
        ])->assertCreated();

        $resposta->assertJsonPath('vendedor_id', $vendedor->id);
    }

    /** Não pode informar mais de um beneficiário (fornecedor, atendente, vendedor) na mesma conta. */
    public function test_criar_conta_a_pagar_rejeita_mais_de_um_beneficiario(): void
    {
        $fornecedor = Fornecedor::create(['empresa_id' => $this->empresa->id, 'razao_social' => 'Fornecedor Teste']);
        $atendente = Atendente::create(['empresa_id' => $this->empresa->id, 'nome' => 'João Atendente']);

        $this->actingAs($this->admin)->postJson("/dashboard/{$this->empresa->slug}/contas-pagar", [
            'fornecedor_id' => $fornecedor->id, 'atendente_id' => $atendente->id,
            'historico' => 'Erro', 'valor' => 100, 'vencimento' => '2026-12-10',
        ])->assertStatus(422);
    }

    /** Relatório de contas a pagar organizado por vencimento, com totais e agrupamento por mês. */
    public function test_relatorio_contas_a_pagar_por_vencimento(): void
    {
        $fornecedor = Fornecedor::create(['empresa_id' => $this->empresa->id, 'razao_social' => 'Fornecedor Teste']);
        $categoria = PlanoContas::create(['empresa_id' => $this->empresa->id, 'nome' => 'Aluguel', 'tipo' => 'despesa']);

        ContaPagar::create([
            'empresa_id' => $this->empresa->id, 'fornecedor_id' => $fornecedor->id, 'plano_conta_id' => $categoria->id,
            'historico' => 'Janeiro', 'valor' => 100, 'vencimento' => '2027-01-10', 'status' => 'em_aberto',
        ]);
        ContaPagar::create([
            'empresa_id' => $this->empresa->id, 'fornecedor_id' => $fornecedor->id,
            'historico' => 'Fevereiro', 'valor' => 200, 'vencimento' => '2027-02-10', 'status' => 'em_aberto',
        ]);
        ContaPagar::create([
            'empresa_id' => $this->empresa->id, 'fornecedor_id' => $fornecedor->id,
            'historico' => 'Fora do período', 'valor' => 999, 'vencimento' => '2026-01-01', 'status' => 'em_aberto',
        ]);

        $resposta = $this->actingAs($this->admin)->getJson(
            "/dashboard/{$this->empresa->slug}/contas-pagar-relatorio?data_inicio=2027-01-01&data_fim=2027-02-28"
        )->assertOk();

        $resposta->assertJsonCount(2, 'linhas');
        $resposta->assertJsonPath('totais.contas', 2);
        $resposta->assertJsonPath('totais.valor', 300);
        $resposta->assertJsonPath('linhas.0.vencimento', '2027-01-10');
        $resposta->assertJsonPath('linhas.0.categoria', 'Aluguel');
        $resposta->assertJsonPath('linhas.0.beneficiario', 'Fornecedor Teste');
        $resposta->assertJsonCount(2, 'por_mes');
        $resposta->assertJsonPath('por_mes.0.mes', '2027-01');
        $resposta->assertJsonPath('por_mes.0.valor', 100);
    }

    /** Conta a receber repetida anualmente (ex.: contrato de 3 anos). */
    public function test_criar_conta_a_receber_repetida_anualmente(): void
    {
        $cliente = Cliente::create(['empresa_id' => $this->empresa->id, 'nome' => 'Cliente Teste', 'consentimento_lgpd' => true]);

        $resposta = $this->actingAs($this->admin)->postJson("/dashboard/{$this->empresa->slug}/contas-receber", [
            'cliente_id' => $cliente->id, 'historico' => 'Contrato', 'valor' => 500, 'vencimento' => '2026-03-01',
            'repetir_quantidade' => 3, 'repetir_intervalo' => 'anual',
        ])->assertCreated();

        $this->assertSame(3, ContaReceber::count());
        $resposta->assertJsonPath('0.vencimento', '2026-03-01T00:00:00.000000Z');
        $resposta->assertJsonPath('1.vencimento', '2027-03-01T00:00:00.000000Z');
        $resposta->assertJsonPath('2.vencimento', '2028-03-01T00:00:00.000000Z');
    }

    public function test_edita_conta_a_pagar_em_aberto(): void
    {
        $fornecedor = Fornecedor::create(['empresa_id' => $this->empresa->id, 'razao_social' => 'Fornecedor Teste']);
        $conta = ContaPagar::create([
            'empresa_id' => $this->empresa->id, 'fornecedor_id' => $fornecedor->id, 'historico' => 'Original',
            'valor' => 0, 'vencimento' => '2026-12-20', 'status' => 'em_aberto',
        ]);

        $resposta = $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/contas-pagar/{$conta->id}", [
            'fornecedor_id' => $fornecedor->id, 'historico' => 'Corrigida', 'valor' => 250, 'vencimento' => '2027-01-20',
        ])->assertOk();

        $resposta->assertJsonPath('historico', 'Corrigida');
        $resposta->assertJsonPath('valor', '250.00');
        $this->assertEquals('2027-01-20', $conta->fresh()->vencimento->toDateString());
    }

    public function test_nao_permite_editar_conta_a_pagar_ja_paga(): void
    {
        $conta = ContaPagar::create([
            'empresa_id' => $this->empresa->id, 'valor' => 100, 'vencimento' => now(), 'status' => 'pago',
        ]);

        $resposta = $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/contas-pagar/{$conta->id}", [
            'valor' => 50, 'vencimento' => now()->toDateString(),
        ]);

        $resposta->assertStatus(422);
    }

    public function test_nao_permite_editar_conta_a_pagar_para_valor_menor_que_o_ja_pago(): void
    {
        $banco = Banco::create(['empresa_id' => $this->empresa->id, 'nome' => 'Banco Teste', 'tipo_conta' => 'corrente', 'saldo_inicial' => 0, 'ativo' => true]);
        $conta = ContaPagar::create([
            'empresa_id' => $this->empresa->id, 'valor' => 100, 'vencimento' => now(), 'status' => 'em_aberto',
        ]);
        $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/contas-pagar/{$conta->id}/pagar", [
            'banco_id' => $banco->id, 'valor' => 60,
        ])->assertOk();

        $resposta = $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/contas-pagar/{$conta->id}", [
            'valor' => 50, 'vencimento' => now()->toDateString(),
        ]);

        $resposta->assertStatus(422);
    }

    public function test_edita_conta_a_receber_em_aberto(): void
    {
        $cliente = Cliente::create(['empresa_id' => $this->empresa->id, 'nome' => 'Cliente Teste', 'consentimento_lgpd' => true]);
        $conta = ContaReceber::create([
            'empresa_id' => $this->empresa->id, 'cliente_id' => $cliente->id, 'historico' => 'Original',
            'valor' => 0, 'vencimento' => '2026-12-20', 'status' => 'em_aberto',
        ]);

        $resposta = $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/contas-receber/{$conta->id}", [
            'cliente_id' => $cliente->id, 'historico' => 'Corrigida', 'valor' => 300, 'vencimento' => '2027-01-20',
        ])->assertOk();

        $resposta->assertJsonPath('historico', 'Corrigida');
        $resposta->assertJsonPath('valor', '300.00');
    }

    public function test_nao_permite_editar_conta_a_receber_ja_recebida(): void
    {
        $conta = ContaReceber::create([
            'empresa_id' => $this->empresa->id, 'valor' => 100, 'vencimento' => now(), 'status' => 'pago',
        ]);

        $resposta = $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/contas-receber/{$conta->id}", [
            'valor' => 50, 'vencimento' => now()->toDateString(),
        ]);

        $resposta->assertStatus(422);
    }

    public function test_marcar_conta_a_receber_paga_com_banco_lanca_movimento_de_credito(): void
    {
        $banco = Banco::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Banco Teste', 'tipo_conta' => 'corrente',
            'saldo_inicial' => 0, 'ativo' => true,
        ]);
        $forma = FormaPagamento::create(['empresa_id' => $this->empresa->id, 'descricao' => 'Pix', 'tipo' => 'pix', 'ativo' => true]);
        $cliente = Cliente::create(['empresa_id' => $this->empresa->id, 'nome' => 'Cliente Teste', 'consentimento_lgpd' => true]);
        $conta = ContaReceber::create([
            'empresa_id' => $this->empresa->id, 'cliente_id' => $cliente->id,
            'valor' => 300, 'vencimento' => now(), 'status' => 'em_aberto',
        ]);

        $response = $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/contas-receber/{$conta->id}/pagar", ['banco_id' => $banco->id, 'forma_pagamento_id' => $forma->id]);

        $response->assertOk()->assertJsonPath('status', 'pago');
        $this->assertSame(1, GravaBanco::where('banco_id', $banco->id)->where('tipo', 'credito')->count());
        $this->assertNotNull($conta->fresh()->recebido_em);
    }

    public function test_receber_sem_informar_banco_usa_o_caixa_geral_da_empresa(): void
    {
        $forma = FormaPagamento::create(['empresa_id' => $this->empresa->id, 'descricao' => 'Dinheiro', 'tipo' => 'dinheiro', 'ativo' => true]);
        $cliente = Cliente::create(['empresa_id' => $this->empresa->id, 'nome' => 'Cliente Teste', 'consentimento_lgpd' => true]);
        $conta = ContaReceber::create([
            'empresa_id' => $this->empresa->id, 'cliente_id' => $cliente->id,
            'valor' => 120, 'vencimento' => now(), 'status' => 'em_aberto',
        ]);

        $response = $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/contas-receber/{$conta->id}/pagar", ['forma_pagamento_id' => $forma->id]);

        $response->assertOk()->assertJsonPath('status', 'pago');

        $caixa = Banco::where('empresa_id', $this->empresa->id)->where('eh_caixa_geral', true)->first();
        $this->assertNotNull($caixa, 'Caixa (dinheiro) deveria ter sido criado automaticamente.');
        $this->assertSame(1, GravaBanco::where('banco_id', $caixa->id)->where('conta_receber_id', $conta->id)->count());
    }

    public function test_recebimento_parcial_mantem_conta_parcial_ate_quitar(): void
    {
        $forma = FormaPagamento::create(['empresa_id' => $this->empresa->id, 'descricao' => 'Dinheiro', 'tipo' => 'dinheiro', 'ativo' => true]);
        $cliente = Cliente::create(['empresa_id' => $this->empresa->id, 'nome' => 'Cliente Teste', 'consentimento_lgpd' => true]);
        $conta = ContaReceber::create([
            'empresa_id' => $this->empresa->id, 'cliente_id' => $cliente->id,
            'valor' => 300, 'vencimento' => now(), 'status' => 'em_aberto',
        ]);

        $primeira = $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/contas-receber/{$conta->id}/pagar", ['valor' => 100, 'forma_pagamento_id' => $forma->id]);
        $primeira->assertOk()->assertJsonPath('status', 'parcial');
        $this->assertNull($conta->fresh()->recebido_em);

        $segunda = $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/contas-receber/{$conta->id}/pagar", ['valor' => 200, 'forma_pagamento_id' => $forma->id]);
        $segunda->assertOk()->assertJsonPath('status', 'pago');
        $this->assertNotNull($conta->fresh()->recebido_em);
    }

    public function test_nao_permite_receber_duas_vezes_a_mesma_conta_a_receber(): void
    {
        $banco = Banco::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Banco Teste', 'tipo_conta' => 'corrente',
            'saldo_inicial' => 0, 'ativo' => true,
        ]);
        $forma = FormaPagamento::create(['empresa_id' => $this->empresa->id, 'descricao' => 'Pix', 'tipo' => 'pix', 'ativo' => true]);
        $cliente = Cliente::create(['empresa_id' => $this->empresa->id, 'nome' => 'Cliente Teste', 'consentimento_lgpd' => true]);
        $conta = ContaReceber::create([
            'empresa_id' => $this->empresa->id, 'cliente_id' => $cliente->id,
            'valor' => 300, 'vencimento' => now(), 'status' => 'em_aberto',
        ]);

        $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/contas-receber/{$conta->id}/pagar", ['banco_id' => $banco->id, 'forma_pagamento_id' => $forma->id])
            ->assertOk();

        $response = $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/contas-receber/{$conta->id}/pagar", ['banco_id' => $banco->id, 'forma_pagamento_id' => $forma->id]);

        $response->assertStatus(422);
        $this->assertSame(1, GravaBanco::where('banco_id', $banco->id)->where('tipo', 'credito')->count());
    }

    public function test_estorna_baixa_de_conta_a_receber_e_remove_movimento_bancario(): void
    {
        $banco = Banco::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Banco Teste', 'tipo_conta' => 'corrente',
            'saldo_inicial' => 0, 'ativo' => true,
        ]);
        $forma = FormaPagamento::create(['empresa_id' => $this->empresa->id, 'descricao' => 'Pix', 'tipo' => 'pix', 'ativo' => true]);
        $cliente = Cliente::create(['empresa_id' => $this->empresa->id, 'nome' => 'Cliente Teste', 'consentimento_lgpd' => true]);
        $conta = ContaReceber::create([
            'empresa_id' => $this->empresa->id, 'cliente_id' => $cliente->id,
            'valor' => 300, 'vencimento' => now(), 'status' => 'em_aberto',
        ]);

        $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/contas-receber/{$conta->id}/pagar", ['banco_id' => $banco->id, 'forma_pagamento_id' => $forma->id])
            ->assertOk();

        $response = $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/contas-receber/{$conta->id}/estornar");

        $response->assertOk()->assertJsonPath('status', 'em_aberto');
        $this->assertNull($conta->fresh()->recebido_em);
        $this->assertSame(0, GravaBanco::where('conta_receber_id', $conta->id)->count());
    }

    public function test_contas_a_receber_vencidas_viram_atrasadas_ao_listar(): void
    {
        $cliente = Cliente::create(['empresa_id' => $this->empresa->id, 'nome' => 'Cliente Teste', 'consentimento_lgpd' => true]);
        $conta = ContaReceber::create([
            'empresa_id' => $this->empresa->id, 'cliente_id' => $cliente->id,
            'valor' => 100, 'vencimento' => now()->subDays(3), 'status' => 'em_aberto',
        ]);

        $this->actingAs($this->admin)->getJson("/dashboard/{$this->empresa->slug}/contas-receber")->assertOk();

        $this->assertSame('atrasado', $conta->fresh()->status);
    }

    public function test_extrato_bancario_calcula_saldo_corrente(): void
    {
        $banco = Banco::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Banco Teste', 'tipo_conta' => 'corrente',
            'saldo_inicial' => 1000, 'ativo' => true,
        ]);

        GravaBanco::create([
            'empresa_id' => $this->empresa->id, 'banco_id' => $banco->id, 'data_movimento' => now()->subDay(),
            'tipo' => 'credito', 'valor' => 200, 'origem' => 'manual',
        ]);
        GravaBanco::create([
            'empresa_id' => $this->empresa->id, 'banco_id' => $banco->id, 'data_movimento' => now(),
            'tipo' => 'debito', 'valor' => 300, 'origem' => 'manual',
        ]);

        $response = $this->actingAs($this->admin)->getJson("/dashboard/{$this->empresa->slug}/bancos/{$banco->id}/extrato");

        $response->assertOk();
        // saldo inicial 1000 + 200 credito - 300 debito = 900
        $this->assertEquals(900.0, $response->json('saldo_atual'));
        $this->assertCount(2, $response->json('movimentos'));
    }

    public function test_lancar_movimento_bancario_manual(): void
    {
        $banco = Banco::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Banco Teste', 'tipo_conta' => 'corrente', 'ativo' => true,
        ]);

        $response = $this->actingAs($this->admin)->postJson("/dashboard/{$this->empresa->slug}/bancos/{$banco->id}/movimentos", [
            'data_movimento' => now()->toDateString(), 'tipo' => 'credito', 'valor' => 500, 'descricao' => 'Depósito',
        ]);

        $response->assertCreated()->assertJsonPath('origem', 'manual');
    }

    // ---- Caixa (PDV) ----

    public function test_abrir_caixa(): void
    {
        $response = $this->actingAs($this->caixa)->postJson("/pdv/{$this->empresa->slug}/caixa-abrir", [
            'valor' => 100,
        ]);

        $response->assertCreated()->assertJsonPath('tipo', 'abertura');
    }

    public function test_nao_permite_abrir_caixa_ja_aberto(): void
    {
        $this->actingAs($this->caixa)->postJson("/pdv/{$this->empresa->slug}/caixa-abrir", ['valor' => 100]);

        $response = $this->actingAs($this->caixa)->postJson("/pdv/{$this->empresa->slug}/caixa-abrir", ['valor' => 50]);

        $response->assertStatus(422);
    }

    public function test_sangria_e_suprimento_alteram_saldo_do_caixa(): void
    {
        $this->actingAs($this->caixa)->postJson("/pdv/{$this->empresa->slug}/caixa-abrir", ['valor' => 100]);
        $this->actingAs($this->caixa)->postJson("/pdv/{$this->empresa->slug}/caixa-suprimento", ['valor' => 50]);
        $this->actingAs($this->caixa)->postJson("/pdv/{$this->empresa->slug}/caixa-sangria", ['valor' => 30]);

        $response = $this->actingAs($this->caixa)->getJson("/pdv/{$this->empresa->slug}/caixa-status");

        $response->assertOk()->assertJsonPath('status', 'aberto');
        // 100 abertura + 50 suprimento - 30 sangria = 120
        $this->assertEquals(120.0, $response->json('saldo'));
    }

    public function test_nao_permite_sangria_sem_caixa_aberto(): void
    {
        $response = $this->actingAs($this->caixa)->postJson("/pdv/{$this->empresa->slug}/caixa-sangria", ['valor' => 30]);

        $response->assertStatus(422);
    }

    public function test_fechar_caixa_e_depois_reabrir_funciona(): void
    {
        $this->actingAs($this->caixa)->postJson("/pdv/{$this->empresa->slug}/caixa-abrir", ['valor' => 100]);
        $this->actingAs($this->caixa)->postJson("/pdv/{$this->empresa->slug}/caixa-fechar", ['valor' => 100]);

        $statusApósFechar = $this->actingAs($this->caixa)->getJson("/pdv/{$this->empresa->slug}/caixa-status");
        $statusApósFechar->assertOk()->assertJsonPath('status', 'fechado');

        $reabrir = $this->actingAs($this->caixa)->postJson("/pdv/{$this->empresa->slug}/caixa-abrir", ['valor' => 80]);
        $reabrir->assertCreated();
    }

    public function test_extrato_de_caixa_lista_movimentos(): void
    {
        $this->actingAs($this->caixa)->postJson("/pdv/{$this->empresa->slug}/caixa-abrir", ['valor' => 100]);
        $this->actingAs($this->caixa)->postJson("/pdv/{$this->empresa->slug}/caixa-sangria", ['valor' => 20]);

        $response = $this->actingAs($this->caixa)->getJson("/pdv/{$this->empresa->slug}/caixa-extrato");

        $response->assertOk()->assertJsonCount(2);
    }

    /**
     * Abertura/fechamento de caixa transfere automaticamente entre as contas de
     * controle do dinheiro físico (003.005 Fundo de Caixa Diário / 003.006 Caixa
     * Físico Controle), quando ambas existem no plano de contas da empresa.
     */
    public function test_fechamento_e_abertura_de_caixa_transferem_entre_fundo_e_caixa_fisico_controle(): void
    {
        $fundo = \App\Models\PlanoContas::create([
            'empresa_id' => $this->empresa->id, 'codigo' => '003.005', 'nome' => 'FUNDO DE CAIXA DIARIO', 'tipo' => 'resultado',
        ]);
        $caixaFisico = \App\Models\PlanoContas::create([
            'empresa_id' => $this->empresa->id, 'codigo' => '003.006', 'nome' => 'CAIXA FISICO CONTROLE', 'tipo' => 'resultado',
        ]);

        $this->actingAs($this->caixa)->postJson("/pdv/{$this->empresa->slug}/caixa-abrir", ['valor' => 100])->assertCreated();

        // Abertura: sai do Fundo (003.005), entra no Caixa Físico Controle (003.006).
        $this->assertEquals(-100.0, (float) \App\Models\LancamentoPlanoConta::where('plano_conta_id', $fundo->id)->sum('valor'));
        $this->assertEquals(100.0, (float) \App\Models\LancamentoPlanoConta::where('plano_conta_id', $caixaFisico->id)->sum('valor'));
        $this->assertSame(1, \App\Models\TransferenciaPlanoContas::count());

        $this->actingAs($this->caixa)->postJson("/pdv/{$this->empresa->slug}/caixa-fechar", [
            'valor' => 130, 'observacao' => 'Sobra de dinheiro contada no fechamento (teste)',
        ])->assertCreated();

        // Fechamento: sai do Caixa Físico Controle (003.006), entra no Fundo (003.005).
        // Saldo final: Fundo = -100 + 130 = 30; Caixa Físico = 100 - 130 = -30.
        $this->assertEquals(30.0, (float) \App\Models\LancamentoPlanoConta::where('plano_conta_id', $fundo->id)->sum('valor'));
        $this->assertEquals(-30.0, (float) \App\Models\LancamentoPlanoConta::where('plano_conta_id', $caixaFisico->id)->sum('valor'));
        $this->assertSame(2, \App\Models\TransferenciaPlanoContas::count());
    }

    /** Sem as contas 003.005/003.006 cadastradas, abrir/fechar caixa continua funcionando normalmente (sem lançar nada). */
    public function test_abertura_e_fechamento_de_caixa_funcionam_sem_as_contas_de_controle_cadastradas(): void
    {
        $this->actingAs($this->caixa)->postJson("/pdv/{$this->empresa->slug}/caixa-abrir", ['valor' => 100])->assertCreated();
        $this->actingAs($this->caixa)->postJson("/pdv/{$this->empresa->slug}/caixa-fechar", ['valor' => 100])->assertCreated();

        $this->assertSame(0, \App\Models\TransferenciaPlanoContas::count());
        $this->assertSame(0, \App\Models\LancamentoPlanoConta::count());
    }

    public function test_isolamento_multi_tenant_do_caixa(): void
    {
        $this->actingAs($this->caixa)->postJson("/pdv/{$this->empresa->slug}/caixa-abrir", ['valor' => 100]);

        $plano = Plano::create(['nome' => 'Outro', 'valor_mensal' => 99]);
        $this->asSuperAdmin();
        $outraEmpresa = Empresa::create([
            'razao_social' => 'Outra Empresa', 'cnpj' => '66.666.666/0001-66',
            'slug' => 'outra-empresa-caixa', 'plano_id' => $plano->id, 'status' => 'ativa',
        ]);
        $outroCaixa = User::create([
            'name' => 'Outro Caixa', 'email' => 'caixa@outra-empresa-caixa.com',
            'password' => bcrypt('senha-teste'), 'empresa_id' => $outraEmpresa->id, 'perfil' => 'caixa',
        ]);

        // Outra empresa não vê o caixa aberto da primeira - consegue abrir o próprio.
        $response = $this->actingAs($outroCaixa)->postJson("/pdv/{$outraEmpresa->slug}/caixa-abrir", ['valor' => 10]);
        $response->assertCreated();
    }
}
