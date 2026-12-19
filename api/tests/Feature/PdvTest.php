<?php

namespace Tests\Feature;

use App\Models\AgendaVisitacao;
use App\Models\ConfigFiscal;
use App\Models\Cupom;
use App\Models\BandeiraCartao;
use App\Models\DescontoPdv;
use App\Models\DocumentoFiscal;
use App\Models\Empresa;
use App\Models\FormaPagamento;
use App\Models\KitComponente;
use App\Models\Plano;
use App\Models\Produto;
use App\Models\ProdutoVariacao;
use App\Models\User;
use App\Models\Atendente;
use App\Models\Vendedor;
use App\Models\Venda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenantContext;
use Tests\TestCase;

/**
 * PDV (frente de caixa) - Escopo v2, seção 2.2.
 */
class PdvTest extends TestCase
{
    use InteractsWithTenantContext, RefreshDatabase;

    private Empresa $empresa;

    private User $usuario;

    private Produto $produto;

    private Atendente $atendentePadrao;

    private FormaPagamento $formaPagamentoPadrao;

    private Vendedor $vendedorPadrao;

    protected function setUp(): void
    {
        parent::setUp();

        $this->asSuperAdmin();
        $plano = Plano::create(['nome' => 'Completo', 'valor_mensal' => 299.90]);

        $this->empresa = Empresa::create([
            'razao_social' => 'Empresa PDV Teste',
            'cnpj' => '11.111.111/0001-11',
            'slug' => 'pdv-teste',
            'modulo_agendamento_ativo' => true,
            'plano_id' => $plano->id,
            'status' => 'ativa',
        ]);

        $this->usuario = User::create([
            'name' => 'Caixa Teste',
            'email' => 'caixa@pdv-teste.com',
            'password' => bcrypt('senha-teste'),
            'empresa_id' => $this->empresa->id,
            'perfil' => 'caixa',
        ]);

        $this->actingAs($this->usuario);
        $this->asEmpresa($this->empresa->id);

        $this->produto = Produto::create([
            'empresa_id' => $this->empresa->id,
            'nome' => 'Chopp Artesanal 500ml',
            'tipo' => 'fisico',
            'preco_venda' => 18.00,
            'estoque_atual' => 10,
        ]);

        $this->atendentePadrao = Atendente::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Atendente Padrão', 'ativo' => true,
        ]);
        $this->formaPagamentoPadrao = FormaPagamento::create([
            'empresa_id' => $this->empresa->id, 'descricao' => 'Dinheiro',
            'tipo' => 'dinheiro', 'codigo_tpag' => '01', 'ativo' => true,
        ]);
        $this->vendedorPadrao = Vendedor::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Vendedor Padrão', 'telefone' => '11999990000',
            'chave_pix' => 'vendedor@padrao.com', 'percentual_comissao' => 5, 'ativo' => true,
        ]);
    }

    public function test_lista_produtos_por_busca(): void
    {
        Produto::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Kit Degustação',
            'tipo' => 'fisico', 'preco_venda' => 85.00,
        ]);

        $response = $this->getJson("/pdv/{$this->empresa->slug}/produtos?busca=chopp");

        $response->assertOk()->assertJsonCount(1);
    }

    /**
     * Kit "Caneca (fixa) + 2 cervejas à escolha" por R$ 50 (soma dos itens: 10 + 2 x 18 = 46).
     *
     * @return array{kit: Produto, caneca: Produto, sabores: array<int, ProdutoVariacao>}
     */
    private function criarKit(): array
    {
        $caneca = Produto::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Caneca', 'tipo' => 'fisico', 'preco_venda' => 10, 'estoque_atual' => 5,
        ]);
        $cerveja = Produto::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Cerveja Artesanal', 'tipo' => 'fisico', 'preco_venda' => 18,
        ]);
        $sabores = collect(['Pilsen', 'IPA'])->map(fn ($nome) => ProdutoVariacao::create([
            'empresa_id' => $this->empresa->id, 'produto_id' => $cerveja->id, 'tamanho' => $nome, 'estoque_atual' => 10,
        ]))->all();
        $kit = Produto::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Kit Caneca + 2 Cervejas',
            'tipo' => 'fisico', 'preco_venda' => 50.00, 'eh_kit' => true,
        ]);
        KitComponente::create(['empresa_id' => $this->empresa->id, 'kit_id' => $kit->id, 'produto_id' => $caneca->id, 'tipo' => 'fixo', 'quantidade' => 1]);
        KitComponente::create(['empresa_id' => $this->empresa->id, 'kit_id' => $kit->id, 'produto_id' => $cerveja->id, 'tipo' => 'escolha', 'quantidade' => 2]);

        return compact('kit', 'caneca', 'sabores');
    }

    private function venderKit(Produto $kit, array $escolhas, string $tipoDoc = 'nao_fiscal')
    {
        return $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => $tipoDoc,
            'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $kit->id, 'quantidade' => 1, 'escolhas' => $escolhas]],
        ]);
    }

    public function test_kit_aparece_no_pdv_com_a_composicao(): void
    {
        ['kit' => $kit] = $this->criarKit();

        $json = collect($this->getJson("/pdv/{$this->empresa->slug}/produtos?busca=Kit Caneca")->assertOk()->json())->firstWhere('id', $kit->id);

        $this->assertTrue($json['kit']['disponivel']);
        $this->assertSame('Caneca', $json['kit']['fixos'][0]['nome']);
        $this->assertSame(2, $json['kit']['escolhas'][0]['quantidade']);
        $this->assertCount(2, $json['kit']['escolhas'][0]['variacoes']);
    }

    public function test_venda_de_kit_cobra_o_preco_do_kit_e_baixa_cada_componente(): void
    {
        ['kit' => $kit, 'caneca' => $caneca, 'sabores' => [$pilsen, $ipa]] = $this->criarKit();

        $this->venderKit($kit, [['variacao_id' => $pilsen->id, 'quantidade' => 1], ['variacao_id' => $ipa->id, 'quantidade' => 1]])
            ->assertCreated()
            ->assertJsonPath('valor_total', '50.00')
            ->assertJsonCount(3, 'itens.0.composicao');

        $this->assertSame(4, $caneca->fresh()->estoque_atual);
        $this->assertSame(9, $pilsen->fresh()->estoque_atual);
        $this->assertSame(9, $ipa->fresh()->estoque_atual);
    }

    public function test_venda_de_kit_exige_a_quantidade_de_escolhas_do_kit(): void
    {
        ['kit' => $kit, 'caneca' => $caneca, 'sabores' => [$pilsen]] = $this->criarKit();

        $this->venderKit($kit, [['variacao_id' => $pilsen->id, 'quantidade' => 1]])->assertStatus(422);

        $this->assertSame(5, $caneca->fresh()->estoque_atual);
        $this->assertSame(10, $pilsen->fresh()->estoque_atual);
    }

    /**
     * Kit Coringa: 3 itens à escolha - 3 cervejas OU 2 cervejas + 1 copo (Windsor ou Caldereta).
     * Cerveja entra com teto 3 e Copo com teto 1.
     *
     * @return array{kit: Produto, cervejas: array<int, ProdutoVariacao>, copos: array<int, ProdutoVariacao>}
     */
    private function criarKitCoringa(): array
    {
        $cerveja = Produto::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Cerveja Artesanal', 'tipo' => 'fisico', 'preco_venda' => 18,
        ]);
        $cervejas = collect(['Pilsen', 'IPA'])->map(fn ($nome) => ProdutoVariacao::create([
            'empresa_id' => $this->empresa->id, 'produto_id' => $cerveja->id, 'tamanho' => $nome, 'estoque_atual' => 10,
        ]))->all();
        $copo = Produto::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Copo', 'tipo' => 'fisico', 'preco_venda' => 20,
        ]);
        $copos = collect(['Windsor', 'Caldereta'])->map(fn ($nome) => ProdutoVariacao::create([
            'empresa_id' => $this->empresa->id, 'produto_id' => $copo->id, 'tamanho' => $nome, 'estoque_atual' => 5,
        ]))->all();
        $kit = Produto::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Kit Coringa', 'tipo' => 'fisico',
            'preco_venda' => 60.00, 'eh_kit' => true, 'kit_total_escolhas' => 3,
        ]);
        KitComponente::create(['empresa_id' => $this->empresa->id, 'kit_id' => $kit->id, 'produto_id' => $cerveja->id, 'tipo' => 'escolha', 'quantidade' => 3]);
        KitComponente::create(['empresa_id' => $this->empresa->id, 'kit_id' => $kit->id, 'produto_id' => $copo->id, 'tipo' => 'escolha', 'quantidade' => 1]);

        return compact('kit', 'cervejas', 'copos');
    }

    public function test_kit_coringa_aceita_tres_cervejas(): void
    {
        ['kit' => $kit, 'cervejas' => [$pilsen, $ipa]] = $this->criarKitCoringa();

        $this->venderKit($kit, [['variacao_id' => $pilsen->id, 'quantidade' => 2], ['variacao_id' => $ipa->id, 'quantidade' => 1]])
            ->assertCreated()->assertJsonPath('valor_total', '60.00');

        $this->assertSame(8, $pilsen->fresh()->estoque_atual);
        $this->assertSame(9, $ipa->fresh()->estoque_atual);
    }

    public function test_kit_coringa_aceita_duas_cervejas_e_um_copo_windsor_ou_caldereta(): void
    {
        ['kit' => $kit, 'cervejas' => [$pilsen], 'copos' => [$windsor, $caldereta]] = $this->criarKitCoringa();

        $this->venderKit($kit, [['variacao_id' => $pilsen->id, 'quantidade' => 2], ['variacao_id' => $caldereta->id, 'quantidade' => 1]])
            ->assertCreated()->assertJsonCount(2, 'itens.0.composicao');

        $this->assertSame(8, $pilsen->fresh()->estoque_atual);
        $this->assertSame(4, $caldereta->fresh()->estoque_atual);
        $this->assertSame(5, $windsor->fresh()->estoque_atual);
    }

    public function test_kit_coringa_recusa_mais_de_um_copo_e_total_diferente_de_tres(): void
    {
        ['kit' => $kit, 'cervejas' => [$pilsen], 'copos' => [$windsor, $caldereta]] = $this->criarKitCoringa();

        // 1 cerveja + 2 copos: passa do máximo de copos
        $this->venderKit($kit, [['variacao_id' => $pilsen->id, 'quantidade' => 1], ['variacao_id' => $windsor->id, 'quantidade' => 1], ['variacao_id' => $caldereta->id, 'quantidade' => 1]])
            ->assertStatus(422);
        // só 2 itens
        $this->venderKit($kit, [['variacao_id' => $pilsen->id, 'quantidade' => 2]])->assertStatus(422);
        // 4 itens
        $this->venderKit($kit, [['variacao_id' => $pilsen->id, 'quantidade' => 4]])->assertStatus(422);

        $this->assertSame(10, $pilsen->fresh()->estoque_atual);
        $this->assertSame(5, $windsor->fresh()->estoque_atual);
    }

    /**
     * Kit Coringa como no cadastro real: cerveja com variações (teto 3) + COPO WINDSOR e COPO CALDERETA,
     * produtos simples no mesmo grupo "Copo" (teto conjunto 1), total de 3 itens.
     *
     * @return array{kit: Produto, pilsen: ProdutoVariacao, windsor: Produto, caldereta: Produto}
     */
    private function criarKitCoringaComCoposSimples(): array
    {
        $cerveja = Produto::create(['empresa_id' => $this->empresa->id, 'nome' => 'Cerveja Artesanal', 'tipo' => 'fisico', 'preco_venda' => 18]);
        $pilsen = ProdutoVariacao::create(['empresa_id' => $this->empresa->id, 'produto_id' => $cerveja->id, 'tamanho' => 'Pilsen', 'estoque_atual' => 10]);
        $windsor = Produto::create(['empresa_id' => $this->empresa->id, 'nome' => 'Copo Windsor', 'tipo' => 'fisico', 'preco_venda' => 20, 'estoque_atual' => 5]);
        $caldereta = Produto::create(['empresa_id' => $this->empresa->id, 'nome' => 'Copo Caldereta', 'tipo' => 'fisico', 'preco_venda' => 20, 'estoque_atual' => 5]);
        $kit = Produto::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Kit Coringa', 'tipo' => 'fisico',
            'preco_venda' => 75.00, 'eh_kit' => true, 'kit_total_escolhas' => 3,
        ]);
        KitComponente::create(['empresa_id' => $this->empresa->id, 'kit_id' => $kit->id, 'produto_id' => $cerveja->id, 'tipo' => 'escolha', 'quantidade' => 3]);
        KitComponente::create(['empresa_id' => $this->empresa->id, 'kit_id' => $kit->id, 'produto_id' => $windsor->id, 'tipo' => 'escolha', 'quantidade' => 1, 'grupo' => 'Copo']);
        KitComponente::create(['empresa_id' => $this->empresa->id, 'kit_id' => $kit->id, 'produto_id' => $caldereta->id, 'tipo' => 'escolha', 'quantidade' => 1, 'grupo' => 'Copo']);

        return compact('kit', 'pilsen', 'windsor', 'caldereta');
    }

    public function test_kit_coringa_com_copos_simples_baixa_o_copo_escolhido_e_o_cancelamento_devolve(): void
    {
        ['kit' => $kit, 'pilsen' => $pilsen, 'windsor' => $windsor, 'caldereta' => $caldereta] = $this->criarKitCoringaComCoposSimples();
        $admin = User::create([
            'name' => 'Admin', 'email' => 'admin2@pdv-teste.com', 'password' => bcrypt('senha-teste'),
            'empresa_id' => $this->empresa->id, 'perfil' => 'admin',
        ]);

        $vendaId = $this->venderKit($kit, [['variacao_id' => $pilsen->id, 'quantidade' => 2], ['produto_id' => $caldereta->id, 'quantidade' => 1]])
            ->assertCreated()->assertJsonCount(2, 'itens.0.composicao')->json('id');

        $this->assertSame(8, $pilsen->fresh()->estoque_atual);
        $this->assertSame(4, $caldereta->fresh()->estoque_atual);
        $this->assertSame(5, $windsor->fresh()->estoque_atual);

        $this->actingAs($admin)->postJson("/pdv/{$this->empresa->slug}/vendas/{$vendaId}/cancelar", ['motivo' => 'Teste de cancelamento do kit coringa'])->assertOk();

        $this->assertSame(10, $pilsen->fresh()->estoque_atual);
        $this->assertSame(5, $caldereta->fresh()->estoque_atual);
    }

    public function test_kit_coringa_com_copos_simples_aceita_so_um_copo_no_total_do_grupo(): void
    {
        ['kit' => $kit, 'pilsen' => $pilsen, 'windsor' => $windsor, 'caldereta' => $caldereta] = $this->criarKitCoringaComCoposSimples();

        // Windsor + Caldereta = 2 copos no grupo "Copo" (máx. 1)
        $this->venderKit($kit, [['variacao_id' => $pilsen->id, 'quantidade' => 1], ['produto_id' => $windsor->id, 'quantidade' => 1], ['produto_id' => $caldereta->id, 'quantidade' => 1]])
            ->assertStatus(422);
        // produto fora do kit não vale como opção
        $outro = Produto::create(['empresa_id' => $this->empresa->id, 'nome' => 'Outro', 'tipo' => 'fisico', 'preco_venda' => 5, 'estoque_atual' => 3]);
        $this->venderKit($kit, [['variacao_id' => $pilsen->id, 'quantidade' => 2], ['produto_id' => $outro->id, 'quantidade' => 1]])->assertStatus(422);

        $this->assertSame(10, $pilsen->fresh()->estoque_atual);
        $this->assertSame(5, $windsor->fresh()->estoque_atual);
        $this->assertSame(3, $outro->fresh()->estoque_atual);
    }

    public function test_kit_coringa_com_copos_simples_vai_para_o_pdv_com_um_grupo_copo(): void
    {
        ['kit' => $kit] = $this->criarKitCoringaComCoposSimples();

        $json = collect($this->getJson("/pdv/{$this->empresa->slug}/produtos?busca=Coringa")->assertOk()->json())->firstWhere('id', $kit->id);

        $this->assertCount(2, $json['kit']['escolhas']);
        $this->assertSame('Copo', $json['kit']['escolhas'][1]['nome']);
        $this->assertSame(1, $json['kit']['escolhas'][1]['quantidade']);
        $this->assertSame(['Copo Windsor', 'Copo Caldereta'], collect($json['kit']['escolhas'][1]['variacoes'])->pluck('tamanho')->all());
        $this->assertTrue($json['kit']['escolhas'][1]['variacoes'][0]['simples']);
        $this->assertTrue($json['kit']['disponivel']);
    }

    public function test_kit_coringa_vai_para_o_pdv_com_o_total_de_escolhas(): void
    {
        ['kit' => $kit] = $this->criarKitCoringa();

        $json = collect($this->getJson("/pdv/{$this->empresa->slug}/produtos?busca=Coringa")->assertOk()->json())->firstWhere('id', $kit->id);

        $this->assertSame(3, $json['kit']['total_escolhas']);
        $this->assertTrue($json['kit']['disponivel']);
        $this->assertCount(2, $json['kit']['escolhas']);
    }

    public function test_nfce_do_kit_sai_com_um_item_por_componente_e_o_valor_do_kit_rateado(): void
    {
        ConfigFiscal::create([
            'empresa_id' => $this->empresa->id, 'crt' => '1', 'serie_nfce_atual' => '1',
            'numero_nfce_atual' => 0, 'ambiente_ativo' => 'homologacao',
        ]);
        ['kit' => $kit, 'sabores' => [$pilsen, $ipa]] = $this->criarKit();

        $resposta = $this->venderKit($kit, [['variacao_id' => $pilsen->id, 'quantidade' => 1], ['variacao_id' => $ipa->id, 'quantidade' => 1]], 'fiscal')
            ->assertCreated();

        $itens = DocumentoFiscal::where('venda_id', $resposta->json('id'))->firstOrFail()->itens;

        $this->assertCount(3, $itens);
        $this->assertEqualsWithDelta(50.00, $itens->sum('valor_total'), 0.001);
        // caneca: 10/46 de 50 = 10,87; cervejas: 18/46 de 50 = 19,57 (a última absorve o centavo)
        $this->assertEqualsWithDelta(10.87, (float) $itens->firstWhere('descricao', 'Caneca')->valor_total, 0.001);
    }

    public function test_cancelar_venda_de_kit_devolve_o_estoque_de_cada_componente(): void
    {
        ['kit' => $kit, 'caneca' => $caneca, 'sabores' => [$pilsen, $ipa]] = $this->criarKit();
        $admin = User::create([
            'name' => 'Admin', 'email' => 'admin@pdv-teste.com', 'password' => bcrypt('senha-teste'),
            'empresa_id' => $this->empresa->id, 'perfil' => 'admin',
        ]);

        $vendaId = $this->venderKit($kit, [['variacao_id' => $pilsen->id, 'quantidade' => 2]])->assertCreated()->json('id');
        $this->assertSame(8, $pilsen->fresh()->estoque_atual);

        $this->actingAs($admin)
            ->postJson("/pdv/{$this->empresa->slug}/vendas/{$vendaId}/cancelar", ['motivo' => 'Cliente desistiu da compra'])
            ->assertOk();

        $this->assertSame(5, $caneca->fresh()->estoque_atual);
        $this->assertSame(10, $pilsen->fresh()->estoque_atual);
        $this->assertSame(10, $ipa->fresh()->estoque_atual);
    }

    public function test_produto_somente_loja_virtual_nao_aparece_nem_e_vendido_no_pdv(): void
    {
        $produto = Produto::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Cerveja Exclusiva da Loja',
            'tipo' => 'fisico', 'preco_venda' => 20.00, 'estoque_atual' => 10,
            'loja_virtual' => true, 'somente_loja_virtual' => true,
        ]);

        $this->getJson("/pdv/{$this->empresa->slug}/produtos?busca=Exclusiva")->assertOk()->assertJsonCount(0);

        $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $produto->id, 'quantidade' => 1]],
        ])->assertStatus(422);

        $this->assertSame(10, $produto->fresh()->estoque_atual);
    }

    public function test_produto_desativado_some_do_pdv_e_nao_pode_ser_vendido(): void
    {
        $this->produto->update(['ativo' => false]);

        $this->getJson("/pdv/{$this->empresa->slug}/produtos?busca=chopp")->assertOk()->assertJsonCount(0);

        $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 1]],
        ])->assertStatus(422);

        $this->assertSame(10, $this->produto->fresh()->estoque_atual);
    }

    public function test_venda_nao_fiscal_de_produto_debita_estoque(): void
    {
        $response = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [
                ['produto_id' => $this->produto->id, 'quantidade' => 3],
            ],
        ]);

        $response->assertCreated();
        $response->assertJsonPath('valor_total', '54.00');
        $response->assertJsonPath('canal', 'pdv');
        $this->assertSame(7, $this->produto->fresh()->estoque_atual);
    }

    public function test_venda_com_bandeira_de_cartao_deduz_a_tarifa_da_maquininha(): void
    {
        $cartaoCredito = FormaPagamento::create([
            'empresa_id' => $this->empresa->id, 'descricao' => 'Cartão de Crédito',
            'tipo' => 'cartao_credito', 'codigo_tpag' => '03', 'ativo' => true,
        ]);
        $bandeira = BandeiraCartao::create([
            'empresa_id' => $this->empresa->id, 'descricao' => 'Visa',
            'taxa_credito' => 3.5, 'taxa_debito' => 1.5, 'taxa_pix' => 0.8, 'ativo' => true,
        ]);

        $response = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [[
                'forma_pagamento_id' => $cartaoCredito->id,
                'bandeira_cartao_id' => $bandeira->id,
            ]],
            'itens' => [
                ['produto_id' => $this->produto->id, 'quantidade' => 1],
            ],
        ]);

        $response->assertCreated();

        $venda = Venda::with('pagamentos')->findOrFail($response->json('id'));
        $pagamento = $venda->pagamentos->first();

        $this->assertSame('18.00', $pagamento->valor);
        $this->assertSame('0.63', $pagamento->valor_tarifa);
        $this->assertSame('17.37', $pagamento->valor_liquido);
        $this->assertSame($bandeira->id, $pagamento->bandeira_cartao_id);
    }

    public function test_venda_sem_bandeira_nao_deduz_tarifa(): void
    {
        $cartaoCredito = FormaPagamento::create([
            'empresa_id' => $this->empresa->id, 'descricao' => 'Cartão de Crédito',
            'tipo' => 'cartao_credito', 'codigo_tpag' => '03', 'ativo' => true,
        ]);

        $response = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $cartaoCredito->id]],
            'itens' => [
                ['produto_id' => $this->produto->id, 'quantidade' => 1],
            ],
        ]);

        $response->assertCreated();

        $pagamento = Venda::with('pagamentos')->findOrFail($response->json('id'))->pagamentos->first();
        $this->assertNull($pagamento->valor_tarifa);
        $this->assertNull($pagamento->valor_liquido);
        $this->assertNull($pagamento->bandeira_cartao_id);
    }

    public function test_bandeira_de_cartao_nao_pode_ser_usada_em_dinheiro(): void
    {
        $bandeira = BandeiraCartao::create([
            'empresa_id' => $this->empresa->id, 'descricao' => 'Visa',
            'taxa_credito' => 3.5, 'taxa_debito' => 1.5, 'taxa_pix' => 0.8, 'ativo' => true,
        ]);

        $response = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [[
                'forma_pagamento_id' => $this->formaPagamentoPadrao->id,
                'bandeira_cartao_id' => $bandeira->id,
            ]],
            'itens' => [
                ['produto_id' => $this->produto->id, 'quantidade' => 1],
            ],
        ]);

        $response->assertStatus(422);
    }

    public function test_venda_com_estoque_insuficiente_falha(): void
    {
        $response = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'itens' => [
                ['produto_id' => $this->produto->id, 'quantidade' => 999],
            ],
        ]);

        $response->assertStatus(422);
        $this->assertSame(10, $this->produto->fresh()->estoque_atual);
    }

    public function test_venda_sem_itens_e_sem_agenda_falha(): void
    {
        $response = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
        ]);

        $response->assertStatus(422);
    }

    public function test_venda_com_vendedor_calcula_comissao(): void
    {
        $vendedor = Vendedor::create([
            'empresa_id' => $this->empresa->id,
            'nome' => 'João Vendedor',
            'percentual_comissao' => 10,
            'ativo' => true,
        ]);

        $response = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'vendedor_id' => $vendedor->id,
            'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [
                ['produto_id' => $this->produto->id, 'quantidade' => 2],
            ],
        ]);

        $response->assertCreated();
        $response->assertJsonPath('comissao', '3.60'); // 10% de R$36,00
        $response->assertJsonPath('vendedor.nome', 'João Vendedor');
    }

    public function test_venda_registra_vendedor_e_atendente_separadamente(): void
    {
        $vendedor = Vendedor::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Guia da Visita', 'percentual_comissao' => 10, 'ativo' => true,
        ]);
        $atendente = Atendente::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Quem Operou o Caixa', 'ativo' => true,
        ]);

        $response = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'vendedor_id' => $vendedor->id,
            'atendente_id' => $atendente->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 1]],
        ]);

        $response->assertCreated();
        $response->assertJsonPath('vendedor.nome', 'Guia da Visita');
        $response->assertJsonPath('atendente.nome', 'Quem Operou o Caixa');
    }

    public function test_lista_de_vendedores_do_pdv_nao_expoe_a_chave_pix(): void
    {
        Vendedor::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Vendedor Pix', 'percentual_comissao' => 5,
            'ativo' => true, 'chave_pix' => 'pix@exemplo.com',
        ]);

        $resposta = $this->getJson("/pdv/{$this->empresa->slug}/vendedores")->assertOk();
        $vendedores = collect($resposta->json());
        $this->assertTrue($vendedores->contains('nome', 'Vendedor Pix'));
        $this->assertFalse($vendedores->contains(fn ($v) => array_key_exists('chave_pix', $v)));
    }

    public function test_pdv_cadastra_vendedor_com_comissao_fixa_de_5_por_cento(): void
    {
        $this->postJson("/pdv/{$this->empresa->slug}/vendedores", [
            'nome' => 'Guia Novo', 'telefone' => '(54) 99999-0000', 'chave_pix' => 'guia@exemplo.com',
            'percentual_comissao' => 30, // ignorado: o PDV não define comissão
        ])->assertCreated()->assertJsonPath('nome', 'Guia Novo')->assertJsonMissingPath('chave_pix');

        $vendedor = Vendedor::where('nome', 'Guia Novo')->firstOrFail();
        $this->assertSame('5.00', $vendedor->percentual_comissao);
        $this->assertSame('guia@exemplo.com', $vendedor->chave_pix);
        $this->assertSame('(54) 99999-0000', $vendedor->telefone);
        $this->assertTrue($vendedor->ativo);
        $this->assertSame($this->empresa->id, $vendedor->empresa_id);
    }

    public function test_pdv_exige_nome_celular_e_chave_pix_ao_cadastrar_vendedor(): void
    {
        $this->postJson("/pdv/{$this->empresa->slug}/vendedores", ['nome' => 'Sem Dados'])
            ->assertUnprocessable()->assertJsonValidationErrors(['telefone', 'chave_pix']);
    }

    public function test_lista_atendentes_ativos_para_o_pdv(): void
    {
        Atendente::create(['empresa_id' => $this->empresa->id, 'nome' => 'Ativo', 'ativo' => true]);
        Atendente::create(['empresa_id' => $this->empresa->id, 'nome' => 'Inativo', 'ativo' => false]);

        $response = $this->getJson("/pdv/{$this->empresa->slug}/atendentes");

        $nomes = collect($response->json())->pluck('nome');
        $response->assertOk();
        $this->assertTrue($nomes->contains('Ativo'));
        $this->assertFalse($nomes->contains('Inativo'));
    }

    public function test_venda_de_visita_agendada_reserva_e_confirma_vaga(): void
    {
        $agenda = AgendaVisitacao::create([
            'empresa_id' => $this->empresa->id,
            'data_hora' => now()->addDay(),
            'vagas_total' => 5,
            'vagas_reservadas' => 0,
            'status' => 'aberta',
            'valor_visita' => 60.00,
        ]);

        $response = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'vendedor_id' => $this->vendedorPadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'agenda_visitacao_id' => $agenda->id,
            'agenda_quantidade' => 2,
        ]);

        $response->assertCreated();
        $response->assertJsonPath('valor_total', '120.00');
        $this->assertSame(3, $agenda->fresh()->vagasDisponiveis());
    }

    /** Visita vencida continua vendável por até 8h (pedido do cliente: atraso do visitante). */
    public function test_lista_de_visitas_do_pdv_mantem_vencida_a_venda_dentro_de_8h_e_bloqueia_depois(): void
    {
        $dentroDaTolerancia = AgendaVisitacao::create([
            'empresa_id' => $this->empresa->id, 'data_hora' => now()->subHours(7),
            'vagas_total' => 5, 'vagas_reservadas' => 0, 'status' => 'aberta', 'valor_visita' => 60.00,
        ]);
        $foraDaTolerancia = AgendaVisitacao::create([
            'empresa_id' => $this->empresa->id, 'data_hora' => now()->subHours(9),
            'vagas_total' => 5, 'vagas_reservadas' => 0, 'status' => 'aberta', 'valor_visita' => 60.00,
        ]);
        $futura = AgendaVisitacao::create([
            'empresa_id' => $this->empresa->id, 'data_hora' => now()->addDay(),
            'vagas_total' => 5, 'vagas_reservadas' => 0, 'status' => 'aberta', 'valor_visita' => 60.00,
        ]);

        $resposta = $this->getJson("/pdv/{$this->empresa->slug}/visitas")->assertOk();
        $lista = collect($resposta->json())->keyBy('id');

        // Dentro da tolerância: já passou do horário, mas ainda pode vender.
        $this->assertTrue($lista[$dentroDaTolerancia->id]['vencida']);
        $this->assertTrue($lista[$dentroDaTolerancia->id]['disponivel']);

        // Fora da tolerância (mais de 8h): nem aparece mais na lista.
        $this->assertFalse($lista->has($foraDaTolerancia->id));

        // Futura: normal, disponível e não marcada como vencida.
        $this->assertFalse($lista[$futura->id]['vencida']);
        $this->assertTrue($lista[$futura->id]['disponivel']);
    }

    public function test_venda_de_visita_no_pdv_baixa_o_brinde_configurado(): void
    {
        $caneca = Produto::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Caneca Chopp 300ml', 'tipo' => 'fisico',
            'preco_venda' => 0, 'estoque_atual' => 10,
        ]);
        $this->empresa->update(['produto_brinde_visita_id' => $caneca->id]);

        $agenda = AgendaVisitacao::create([
            'empresa_id' => $this->empresa->id, 'data_hora' => now()->addDay(),
            'vagas_total' => 5, 'vagas_reservadas' => 0, 'status' => 'aberta', 'valor_visita' => 60.00,
        ]);

        $response = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'vendedor_id' => $this->vendedorPadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'agenda_visitacao_id' => $agenda->id,
            'agenda_quantidade' => 2,
        ]);

        $response->assertCreated();
        // A baixa já acontece na hora da venda - o PDV paga sempre na hora.
        $this->assertSame(8, $caneca->fresh()->estoque_atual);
    }

    public function test_venda_na_loja_online_so_baixa_o_brinde_no_checkin(): void
    {
        $caneca = Produto::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Caneca Chopp 300ml', 'tipo' => 'fisico',
            'preco_venda' => 0, 'estoque_atual' => 10,
        ]);
        $this->empresa->update(['produto_brinde_visita_id' => $caneca->id]);

        $agenda = AgendaVisitacao::create([
            'empresa_id' => $this->empresa->id, 'data_hora' => now()->addDay(),
            'vagas_total' => 5, 'vagas_reservadas' => 2, 'status' => 'aberta', 'valor_visita' => 60.00,
        ]);
        $venda = Venda::create([
            'empresa_id' => $this->empresa->id, 'canal' => 'site', 'tipo_doc' => 'nao_fiscal',
            'status_pagamento' => 'pago', 'valor_total' => 120, 'data_venda' => now(),
        ]);
        $venda->itens()->create([
            'empresa_id' => $this->empresa->id, 'agenda_visitacao_id' => $agenda->id,
            'quantidade' => 2, 'valor_unitario' => 60, 'valor_total' => 120,
        ]);

        // Antes do check-in, a venda da loja ainda não baixou o brinde.
        $this->assertSame(10, $caneca->fresh()->estoque_atual);

        $checkIn = $this->postJson("/pdv/{$this->empresa->slug}/verificar/{$venda->id}/check-in", [
            'atendente_id' => $this->atendentePadrao->id,
        ]);

        $checkIn->assertOk();
        $this->assertSame(8, $caneca->fresh()->estoque_atual);
    }

    public function test_checkin_bloqueia_sem_estoque_do_brinde(): void
    {
        $caneca = Produto::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Caneca Chopp 300ml', 'tipo' => 'fisico',
            'preco_venda' => 0, 'estoque_atual' => 1,
        ]);
        $this->empresa->update(['produto_brinde_visita_id' => $caneca->id]);

        $agenda = AgendaVisitacao::create([
            'empresa_id' => $this->empresa->id, 'data_hora' => now()->addDay(),
            'vagas_total' => 5, 'vagas_reservadas' => 2, 'status' => 'aberta', 'valor_visita' => 60.00,
        ]);
        $venda = Venda::create([
            'empresa_id' => $this->empresa->id, 'canal' => 'site', 'tipo_doc' => 'nao_fiscal',
            'status_pagamento' => 'pago', 'valor_total' => 120, 'data_venda' => now(),
        ]);
        $venda->itens()->create([
            'empresa_id' => $this->empresa->id, 'agenda_visitacao_id' => $agenda->id,
            'quantidade' => 2, 'valor_unitario' => 60, 'valor_total' => 120,
        ]);

        $checkIn = $this->postJson("/pdv/{$this->empresa->slug}/verificar/{$venda->id}/check-in", [
            'atendente_id' => $this->atendentePadrao->id,
        ]);

        $checkIn->assertStatus(409);
        $this->assertNull($venda->fresh()->check_in_em);
        $this->assertSame(1, $caneca->fresh()->estoque_atual);
    }

    public function test_venda_falha_sem_atendente_ou_sem_forma_pagamento(): void
    {
        $semAtendente = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 1]],
        ]);
        $semAtendente->assertStatus(422)->assertJsonValidationErrors('atendente_id');

        $semFormaPagamento = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 1]],
        ]);
        $semFormaPagamento->assertStatus(422)->assertJsonValidationErrors('pagamentos');
    }

    public function test_cupom_de_desconto_aplica_so_no_valor_da_visita(): void
    {
        $agenda = AgendaVisitacao::create([
            'empresa_id' => $this->empresa->id, 'data_hora' => now()->addDay(),
            'vagas_total' => 5, 'vagas_reservadas' => 0, 'status' => 'aberta', 'valor_visita' => 100.00,
        ]);
        $cupom = Cupom::create([
            'empresa_id' => $this->empresa->id, 'codigo' => 'DESCONTO10',
            'tipo' => 'percentual', 'valor' => 10, 'ativo' => true,
        ]);

        $response = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'vendedor_id' => $this->vendedorPadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 1]], // R$18, sem desconto
            'agenda_visitacao_id' => $agenda->id,
            'agenda_quantidade' => 1, // R$100, com 10% de desconto = R$90
            'cupom_codigo' => 'desconto10',
        ]);

        $response->assertCreated();
        // 18 (produto, sem desconto) + 90 (visita com 10% off) = 108
        $response->assertJsonPath('valor_total', '108.00');
        $response->assertJsonPath('valor_desconto', '10.00');
        $this->assertSame(1, $cupom->fresh()->usos_realizados);
    }

    public function test_cupom_com_teto_desconta_metade_com_um_unico_ticket_no_pdv(): void
    {
        $agenda = AgendaVisitacao::create([
            'empresa_id' => $this->empresa->id, 'data_hora' => now()->addDay(),
            'vagas_total' => 5, 'vagas_reservadas' => 0, 'status' => 'aberta', 'valor_visita' => 100.00,
        ]);
        // Exemplo do cliente: 15% com teto de R$24 (2+ tickets) -> R$12 com 1 ticket.
        Cupom::create([
            'empresa_id' => $this->empresa->id, 'codigo' => 'DESC15',
            'tipo' => 'percentual', 'valor' => 15, 'valor_maximo_desconto' => 24, 'ativo' => true,
        ]);

        $response = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'vendedor_id' => $this->vendedorPadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'agenda_visitacao_id' => $agenda->id,
            'agenda_quantidade' => 1, // 15% de R$100 seria R$15, mas o teto (1 ticket) é R$12
            'cupom_codigo' => 'DESC15',
        ]);

        $response->assertCreated();
        $response->assertJsonPath('valor_desconto', '12.00');
        $response->assertJsonPath('valor_total', '88.00');
    }

    private function agendaComTicketDe(float $valor, int $vagas = 10): AgendaVisitacao
    {
        return AgendaVisitacao::create([
            'empresa_id' => $this->empresa->id, 'data_hora' => now()->addDay(),
            'vagas_total' => $vagas, 'vagas_reservadas' => 0, 'status' => 'aberta', 'valor_visita' => $valor,
        ]);
    }

    private function descontoPdv(string $descricao, float $percentual, string $aplicaEm, bool $ativo = true): DescontoPdv
    {
        return DescontoPdv::create([
            'empresa_id' => $this->empresa->id, 'descricao' => $descricao,
            'percentual' => $percentual, 'aplica_em' => $aplicaEm, 'ativo' => $ativo,
        ]);
    }

    public function test_desconto_de_produtos_incide_so_nos_produtos(): void
    {
        $agenda = $this->agendaComTicketDe(100);
        $desconto = $this->descontoPdv('10% Produtos', 10, 'produtos');

        $response = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'vendedor_id' => $this->vendedorPadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 2]], // 2 x 18 = 36
            'agenda_visitacao_id' => $agenda->id,
            'agenda_quantidade' => 1, // 100, sem desconto
            'desconto_pdv_id' => $desconto->id,
            'motivo_desconto' => 'Motivo de teste',
        ]);

        // 10% de 36 = 3,60 -> 136 - 3,60 = 132,40 (visita intacta)
        $response->assertCreated();
        $response->assertJsonPath('valor_desconto', '3.60');
        $response->assertJsonPath('valor_total', '132.40');
        $response->assertJsonPath('desconto_pdv_id', $desconto->id);
    }

    public function test_desconto_de_visitas_cobre_no_maximo_dois_tickets_e_nao_toca_produtos(): void
    {
        $agenda = $this->agendaComTicketDe(100);
        $desconto = $this->descontoPdv('50% Visitas', 50, 'visitas');

        $response = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'vendedor_id' => $this->vendedorPadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 1]], // 18, sem desconto
            'agenda_visitacao_id' => $agenda->id,
            'agenda_quantidade' => 3, // 300; 50% só de 2 tickets = 100
            'desconto_pdv_id' => $desconto->id,
            'motivo_desconto' => 'Motivo de teste',
        ]);

        $response->assertCreated();
        $response->assertJsonPath('valor_desconto', '100.00');
        $response->assertJsonPath('valor_total', '218.00'); // 18 + 300 - 100
    }

    public function test_desconto_de_visitas_com_um_ticket_desconta_so_aquele_ticket(): void
    {
        $agenda = $this->agendaComTicketDe(80);
        $desconto = $this->descontoPdv('50% Visitas', 50, 'visitas');

        $response = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'vendedor_id' => $this->vendedorPadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'agenda_visitacao_id' => $agenda->id,
            'agenda_quantidade' => 1,
            'desconto_pdv_id' => $desconto->id,
            'motivo_desconto' => 'Motivo de teste',
        ]);

        $response->assertCreated()->assertJsonPath('valor_total', '40.00');
    }

    public function test_desconto_de_visitas_nao_combina_com_cupom(): void
    {
        $agenda = $this->agendaComTicketDe(100);
        $desconto = $this->descontoPdv('50% Visitas', 50, 'visitas');
        Cupom::create([
            'empresa_id' => $this->empresa->id, 'codigo' => 'DESC10',
            'tipo' => 'percentual', 'valor' => 10, 'ativo' => true,
        ]);

        $response = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'agenda_visitacao_id' => $agenda->id,
            'agenda_quantidade' => 1,
            'cupom_codigo' => 'DESC10',
            'desconto_pdv_id' => $desconto->id,
            'motivo_desconto' => 'Motivo de teste',
        ]);

        $response->assertStatus(422);
        $this->assertSame(0, Cupom::where('codigo', 'DESC10')->first()->usos_realizados);
    }

    public function test_desconto_de_produtos_pode_ser_usado_junto_com_cupom_da_visita(): void
    {
        $agenda = $this->agendaComTicketDe(100);
        $desconto = $this->descontoPdv('10% Produtos', 10, 'produtos');
        Cupom::create([
            'empresa_id' => $this->empresa->id, 'codigo' => 'DESC10',
            'tipo' => 'percentual', 'valor' => 10, 'ativo' => true,
        ]);

        $response = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'vendedor_id' => $this->vendedorPadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 1]], // 18 -> 1,80
            'agenda_visitacao_id' => $agenda->id,
            'agenda_quantidade' => 1, // 100 -> cupom 10
            'cupom_codigo' => 'DESC10',
            'desconto_pdv_id' => $desconto->id,
            'motivo_desconto' => 'Motivo de teste',
        ]);

        $response->assertCreated();
        $response->assertJsonPath('valor_desconto', '11.80');
        $response->assertJsonPath('valor_total', '106.20'); // 118 - 11,80
    }

    public function test_desconto_sem_o_item_correspondente_e_recusado(): void
    {
        $agenda = $this->agendaComTicketDe(100);
        $soProdutos = $this->descontoPdv('10% Produtos', 10, 'produtos');
        $soVisitas = $this->descontoPdv('50% Visitas', 50, 'visitas');

        $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'agenda_visitacao_id' => $agenda->id,
            'agenda_quantidade' => 1, // só visita
            'desconto_pdv_id' => $soProdutos->id,
            'motivo_desconto' => 'Motivo de teste',
        ])->assertStatus(422);

        $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 1]], // só produto
            'desconto_pdv_id' => $soVisitas->id,
            'motivo_desconto' => 'Motivo de teste',
        ])->assertStatus(422);

        $this->assertSame(10, $this->produto->fresh()->estoque_atual); // nada foi baixado
    }

    public function test_desconto_desativado_e_recusado_e_nao_aparece_na_lista_do_pdv(): void
    {
        $this->descontoPdv('10% Produtos', 10, 'produtos');
        $inativo = $this->descontoPdv('Antigo', 20, 'produtos', false);

        $this->getJson("/pdv/{$this->empresa->slug}/descontos")->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.descricao', '10% Produtos');

        $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 1]],
            'desconto_pdv_id' => $inativo->id,
            'motivo_desconto' => 'Motivo de teste',
        ])->assertStatus(422);
    }

    public function test_cupom_sem_visita_agendada_e_rejeitado(): void
    {
        Cupom::create([
            'empresa_id' => $this->empresa->id, 'codigo' => 'SOVISITA',
            'tipo' => 'percentual', 'valor' => 10, 'ativo' => true,
        ]);

        $response = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 1]],
            'cupom_codigo' => 'SOVISITA',
        ]);

        $response->assertStatus(422);
    }

    public function test_venda_fiscal_emite_nfce_via_gateway_simulado(): void
    {
        \App\Models\ConfigFiscal::create([
            'empresa_id' => $this->empresa->id,
            'crt' => '1',
            'serie_nfce_atual' => '1',
            'numero_nfce_atual' => 0,
            'ambiente_ativo' => 'homologacao',
        ]);

        $response = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [
                ['produto_id' => $this->produto->id, 'quantidade' => 1],
            ],
        ]);

        $response->assertCreated();

        $documento = \App\Models\DocumentoFiscal::where('venda_id', $response->json('id'))->first();
        $this->assertNotNull($documento);
        $this->assertSame('autorizada', $documento->status);
    }

    public function test_venda_fiscal_sem_config_fiscal_retorna_422(): void
    {
        $response = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'fiscal',
            'itens' => [
                ['produto_id' => $this->produto->id, 'quantidade' => 1],
            ],
        ]);

        $response->assertStatus(422);
    }

    public function test_caixa_carrega(): void
    {
        $response = $this->get("/pdv/{$this->empresa->slug}/caixa");

        $response->assertOk();
        $response->assertSee('PDV — Frente de Caixa');
    }

    public function test_visitante_nao_autenticado_e_redirecionado_ao_login(): void
    {
        auth()->logout();

        $response = $this->get("/pdv/{$this->empresa->slug}/caixa");

        $response->assertRedirect('/login');
    }

    public function test_confirma_entrada_de_ticket_pago(): void
    {
        $venda = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 1]],
        ])->json('id');

        $busca = $this->getJson("/pdv/{$this->empresa->slug}/verificar/{$venda}");
        $busca->assertOk()->assertJsonPath('status_pagamento', 'pago')->assertJsonPath('check_in_em', null);

        $checkIn = $this->postJson("/pdv/{$this->empresa->slug}/verificar/{$venda}/check-in", [
            'atendente_id' => $this->atendentePadrao->id,
        ]);
        $checkIn->assertOk();
        $this->assertNotNull($checkIn->json('check_in_em'));

        $segundaTentativa = $this->postJson("/pdv/{$this->empresa->slug}/verificar/{$venda}/check-in", [
            'atendente_id' => $this->atendentePadrao->id,
        ]);
        $segundaTentativa->assertStatus(422);
    }

    public function test_ticket_pendente_nao_pode_confirmar_entrada(): void
    {
        $agenda = AgendaVisitacao::create([
            'empresa_id' => $this->empresa->id, 'data_hora' => now()->addDay(),
            'vagas_total' => 5, 'vagas_reservadas' => 0, 'status' => 'aberta', 'valor_visita' => 60.00,
        ]);
        $venda = \App\Models\Venda::create([
            'empresa_id' => $this->empresa->id, 'canal' => 'site', 'tipo_doc' => 'nao_fiscal',
            'status_pagamento' => 'pendente', 'valor_total' => 60, 'data_venda' => now(),
        ]);

        $response = $this->postJson("/pdv/{$this->empresa->slug}/verificar/{$venda->id}/check-in");

        $response->assertStatus(422);
    }

    public function test_venda_abaixo_da_quantidade_minima_e_recusada(): void
    {
        $cerveja = Produto::create([
            'empresa_id' => $this->empresa->id,
            'nome' => 'Cerveja Pilsen 600ml',
            'tipo' => 'fisico',
            'preco_venda' => 12.00,
            'quantidade_minima_venda' => 6,
        ]);
        $sabor1 = \App\Models\ProdutoVariacao::create([
            'empresa_id' => $this->empresa->id, 'produto_id' => $cerveja->id, 'tamanho' => 'Pilsen', 'estoque_atual' => 20,
        ]);
        $sabor2 = \App\Models\ProdutoVariacao::create([
            'empresa_id' => $this->empresa->id, 'produto_id' => $cerveja->id, 'tamanho' => 'IPA', 'estoque_atual' => 20,
        ]);

        $response = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [
                ['produto_id' => $cerveja->id, 'variacao_id' => $sabor1->id, 'quantidade' => 2],
                ['produto_id' => $cerveja->id, 'variacao_id' => $sabor2->id, 'quantidade' => 3],
            ],
        ]);

        $response->assertStatus(422);
        $this->assertSame(20, $sabor1->fresh()->estoque_atual);
        $this->assertSame(20, $sabor2->fresh()->estoque_atual);
    }

    public function test_venda_com_variacoes_misturadas_bate_a_quantidade_minima(): void
    {
        $cerveja = Produto::create([
            'empresa_id' => $this->empresa->id,
            'nome' => 'Cerveja Pilsen 600ml',
            'tipo' => 'fisico',
            'preco_venda' => 12.00,
            'quantidade_minima_venda' => 6,
        ]);
        $sabor1 = \App\Models\ProdutoVariacao::create([
            'empresa_id' => $this->empresa->id, 'produto_id' => $cerveja->id, 'tamanho' => 'Pilsen', 'estoque_atual' => 20,
        ]);
        $sabor2 = \App\Models\ProdutoVariacao::create([
            'empresa_id' => $this->empresa->id, 'produto_id' => $cerveja->id, 'tamanho' => 'IPA', 'estoque_atual' => 20,
        ]);

        $response = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [
                ['produto_id' => $cerveja->id, 'variacao_id' => $sabor1->id, 'quantidade' => 4],
                ['produto_id' => $cerveja->id, 'variacao_id' => $sabor2->id, 'quantidade' => 2],
            ],
        ]);

        $response->assertCreated();
        $response->assertJsonPath('valor_total', '72.00');
        $this->assertSame(16, $sabor1->fresh()->estoque_atual);
        $this->assertSame(18, $sabor2->fresh()->estoque_atual);
    }

    public function test_extrato_do_caixa_mostra_especies_abertura_saidas_e_resultado(): void
    {
        $base = "/pdv/{$this->empresa->slug}";
        $pix = FormaPagamento::create([
            'empresa_id' => $this->empresa->id, 'descricao' => 'PIX', 'tipo' => 'pix', 'codigo_tpag' => '17', 'ativo' => true,
        ]);

        $this->postJson("$base/caixa-abrir", ['valor' => 100])->assertCreated();

        // 2 x R$ 18,00 em dinheiro = 36,00 ; 1 x R$ 18,00 no PIX
        $this->postJson("$base/vendas", [
            'tipo_doc' => 'nao_fiscal', 'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 2]],
        ])->assertCreated();
        $this->postJson("$base/vendas", [
            'tipo_doc' => 'nao_fiscal', 'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $pix->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 1]],
        ])->assertCreated();

        $this->postJson("$base/caixa-suprimento", ['valor' => 20, 'observacao' => 'Troco extra'])->assertCreated();
        $this->postJson("$base/caixa-sangria", ['valor' => 50, 'observacao' => 'Pagamento fornecedor'])->assertCreated();

        // esperado em dinheiro: 100 + 36 + 20 - 50 = 106,00
        $this->get("$base/caixa-extrato-impressao")
            ->assertOk()
            ->assertSee('PIX')
            ->assertSee('Dinheiro')
            ->assertSee('R$ 54,00')
            ->assertSee('Pagamento fornecedor')
            ->assertSee('R$ 106,00');

        $this->postJson("$base/caixa-fechar", ['valor' => 104, 'observacao' => 'Troco dado a mais'])->assertCreated();

        $this->get("$base/caixa-extrato-impressao")
            ->assertOk()
            ->assertSee('Valor contado no fechamento')
            ->assertSee('R$ -2,00');
    }

    public function test_cortesia_zera_a_venda_exige_motivo_e_aparece_no_relatorio_de_descontos(): void
    {
        $base = "/pdv/{$this->empresa->slug}";
        $venda = [
            'tipo_doc' => 'nao_fiscal', 'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 2]],
        ];

        // sem motivo -> recusa
        $this->postJson("$base/vendas", $venda + ['cortesia' => true])
            ->assertStatus(422)->assertJsonPath('message', 'Informe o motivo do desconto.');

        // cortesia com nota fiscal -> recusa
        $this->postJson("$base/vendas", ['tipo_doc' => 'fiscal', 'cortesia' => true, 'motivo_desconto' => 'Parceria'] + $venda)
            ->assertStatus(422);

        $resposta = $this->postJson("$base/vendas", $venda + ['cortesia' => true, 'motivo_desconto' => 'Parceria com a agência'])
            ->assertCreated();
        $resposta->assertJsonPath('valor_total', '0.00');
        $resposta->assertJsonPath('valor_desconto', '36.00');
        $resposta->assertJsonPath('cortesia', true);

        // venda comum sem desconto não entra no relatório
        $this->postJson("$base/vendas", $venda)->assertCreated();

        $admin = User::create([
            'name' => 'Admin Teste', 'email' => 'admin@pdv-teste.com', 'password' => bcrypt('senha-teste'),
            'empresa_id' => $this->empresa->id, 'perfil' => 'admin',
        ]);
        $relatorio = $this->actingAs($admin)->getJson("/dashboard/{$this->empresa->slug}/descontos-relatorio")->assertOk();
        $relatorio->assertJsonCount(1, 'linhas');
        $relatorio->assertJsonPath('linhas.0.id', $resposta->json('id'));
        $relatorio->assertJsonPath('linhas.0.tipo', 'Cortesia');
        $relatorio->assertJsonPath('linhas.0.valor_total', 36);
        $relatorio->assertJsonPath('linhas.0.valor_desconto', 36);
        $relatorio->assertJsonPath('linhas.0.valor_liquido', 0);
        $relatorio->assertJsonPath('linhas.0.atendente', 'Atendente Padrão');
        $relatorio->assertJsonPath('linhas.0.motivo', 'Parceria com a agência');
        $relatorio->assertJsonPath('totais.valor_desconto', 36);
    }

    public function test_venda_lanca_receitas_e_descontos_no_plano_de_contas(): void
    {
        $base = "/pdv/{$this->empresa->slug}";
        $this->produto->update(['preco_custo' => 7.00]);
        $agenda = AgendaVisitacao::create([
            'empresa_id' => $this->empresa->id, 'produto_id' => $this->produto->id, 'data_hora' => now()->addDays(2),
            'vagas_total' => 10, 'vagas_reservadas' => 0, 'status' => 'aberta', 'valor_visita' => 50.00, 'custo_visita' => 10.00,
        ]);
        $descontoVisitas = DescontoPdv::create([
            'empresa_id' => $this->empresa->id, 'descricao' => '50% Visitas', 'percentual' => 50, 'aplica_em' => 'visitas', 'ativo' => true,
        ]);

        // 2 x R$ 18 (custo 7) + 2 visitas de R$ 50 (custo 10), 50% de desconto nas visitas (R$ 50)
        $venda = $this->postJson("$base/vendas", [
            'tipo_doc' => 'nao_fiscal', 'atendente_id' => $this->atendentePadrao->id,
            'vendedor_id' => $this->vendedorPadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 2]],
            'agenda_visitacao_id' => $agenda->id, 'agenda_quantidade' => 2,
            'desconto_pdv_id' => $descontoVisitas->id, 'motivo_desconto' => 'Teste',
        ])->assertCreated();

        $lancado = fn (string $codigo) => (float) \App\Models\LancamentoPlanoConta::query()
            ->whereHas('planoContas', fn ($q) => $q->where('codigo', $codigo))
            ->where('venda_id', $venda->json('id'))->sum('valor');

        $this->assertSame(22.0, $lancado('002.001'));   // 36 - 14
        $this->assertSame(30.0, $lancado('002.002'));   // 100 - 20 - 50
        $this->assertSame(50.0, $lancado('001.015'));   // desconto concedido

        // Resultado do período: receita bruta (venda cheia) - todas as despesas,
        // inclusive o desconto (001.015); líquido (venda - custo - desconto) e custo só
        // aparecem como referência (memo/receita_*_liquida), não entram na conta.
        $admin = User::create([
            'name' => 'Admin DRE', 'email' => 'admin-dre@pdv-teste.com', 'password' => bcrypt('senha-teste'),
            'empresa_id' => $this->empresa->id, 'perfil' => 'admin',
        ]);
        $this->actingAs($admin)->getJson("/dashboard/{$this->empresa->slug}/resultado-relatorio")
            ->assertOk()
            ->assertJsonPath('receita_produtos', 36)
            ->assertJsonPath('receita_produtos_liquida', 22)
            ->assertJsonPath('receita_servicos', 100)
            ->assertJsonPath('receita_servicos_liquida', 30)
            ->assertJsonPath('total_receitas', 136)
            ->assertJsonPath('total_despesas', 50) // 001.015 (desconto) = 50
            ->assertJsonPath('resultado', 86) // 136 - 50
            ->assertJsonPath('memo.custo_total', 34);

        // Cancelar a venda apaga os lançamentos.
        \App\Models\Venda::find($venda->json('id'))->update(['status_pagamento' => 'cancelado', 'cancelada_em' => now()]);
        $this->assertSame(0, \App\Models\LancamentoPlanoConta::where('venda_id', $venda->json('id'))->count());
    }

    public function test_consumo_interno_e_cortesia_viram_despesa_e_ficam_fora_dos_totais_de_vendas(): void
    {
        $base = "/pdv/{$this->empresa->slug}";
        $this->produto->update(['preco_custo' => 7.00]);
        $consumo = FormaPagamento::create([
            'empresa_id' => $this->empresa->id, 'descricao' => 'CONSUMO INTERNO', 'tipo' => 'outro', 'codigo_tpag' => '99', 'ativo' => true,
        ]);
        $venda = fn (array $extra = []) => $this->postJson("$base/vendas", array_merge([
            'tipo_doc' => 'nao_fiscal', 'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 2]],
        ], $extra))->assertCreated()->json('id');

        $normal = $venda();                                                            // 2 x 18 = 36
        $interno = $venda(['pagamentos' => [['forma_pagamento_id' => $consumo->id]], 'motivo_desconto' => 'Uso interno']);   // consumo interno
        $cortesia = $venda(['cortesia' => true, 'motivo_desconto' => 'Parceria']);      // cortesia

        $lancado = fn (int $vendaId, string $codigo) => (float) \App\Models\LancamentoPlanoConta::query()
            ->whereHas('planoContas', fn ($q) => $q->where('codigo', $codigo))
            ->where('venda_id', $vendaId)->sum('valor');

        $this->assertSame(22.0, $lancado($normal, '002.001'));
        // Consumo interno e cortesia caem cada um na sua própria conta de despesa
        // (001.016 e 001.017, respectivamente - ver LancamentoVendaService).
        $this->assertSame(14.0, $lancado($interno, '001.016'));
        $this->assertSame(14.0, $lancado($cortesia, '001.017'));
        foreach ([$interno, $cortesia] as $id) {
            $this->assertSame(0.0, $lancado($id, '002.001'));   // nenhuma receita
            $this->assertSame(0.0, $lancado($id, '001.015'));   // nem desconto concedido
        }

        $admin = User::create([
            'name' => 'Admin CI', 'email' => 'admin-ci@pdv-teste.com', 'password' => bcrypt('senha-teste'),
            'empresa_id' => $this->empresa->id, 'perfil' => 'admin',
        ]);
        $this->actingAs($admin);

        // Relatório de vendas: as 3 aparecem, mas só a normal soma no total.
        $vendas = $this->getJson("/dashboard/{$this->empresa->slug}/vendas-relatorio")->assertOk();
        $vendas->assertJsonCount(3, 'linhas');
        $vendas->assertJsonPath('totais.vendas', 1);
        $vendas->assertJsonPath('totais.valor_total', 36);
        $vendas->assertJsonPath('fora_do_total.vendas', 2);
        $vendas->assertJsonPath('fora_do_total.valor_total', 72);
        $tipos = collect($vendas->json('linhas'))->pluck('tipo_venda', 'id');
        $this->assertSame('Consumo interno', $tipos[$interno]);
        $this->assertSame('Cortesia', $tipos[$cortesia]);
        $this->assertNull($tipos[$normal]);
        $this->assertSame('Uso interno', \App\Models\Venda::find($interno)->motivo_desconto);

        // Consumo interno sem motivo é recusado - igual cortesia/desconto.
        $this->postJson("$base/vendas", [
            'tipo_doc' => 'nao_fiscal', 'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $consumo->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 2]],
        ])->assertStatus(422);

        // Itens vendidos e lucratividade ignoram consumo interno e cortesia.
        $this->getJson("/dashboard/{$this->empresa->slug}/itens-vendidos-relatorio")->assertOk()
            ->assertJsonPath('totais.itens', 1)
            ->assertJsonPath('totais.quantidade', 2);

        // Resultado: receita bruta 36 (só a venda normal tem receita) - consumo
        // interno/cortesia 28 (14 + 14, custo dos itens dados sem cobrança) = 8.
        $this->getJson("/dashboard/{$this->empresa->slug}/resultado-relatorio")->assertOk()
            ->assertJsonPath('total_receitas', 36)
            ->assertJsonPath('receita_produtos_liquida', 22)
            ->assertJsonPath('total_despesas', 28)
            ->assertJsonPath('resultado', 8);
    }

    public function test_comando_lanca_no_plano_de_contas_as_vendas_antigas(): void
    {
        $this->produto->update(['preco_custo' => 7.00]);
        // Venda antiga: paga, com item, sem nenhum lançamento (criada antes do recurso existir).
        $venda = \App\Models\Venda::create([
            'empresa_id' => $this->empresa->id, 'canal' => 'pdv', 'tipo_doc' => 'nao_fiscal',
            'status_pagamento' => 'pago', 'valor_total' => 36.00,
        ]);
        \App\Models\ItemVenda::create([
            'empresa_id' => $this->empresa->id, 'venda_id' => $venda->id, 'produto_id' => $this->produto->id,
            'quantidade' => 2, 'valor_unitario' => 18.00, 'valor_total' => 36.00,
        ]);

        $this->artisan('app:lancar-vendas-plano-contas', ['--simular' => true])->assertSuccessful();
        $this->assertSame(0, \App\Models\LancamentoPlanoConta::where('venda_id', $venda->id)->count());

        $this->artisan('app:lancar-vendas-plano-contas')->assertSuccessful();
        $lancamento = \App\Models\LancamentoPlanoConta::where('venda_id', $venda->id)->first();
        $this->assertSame('receita_produtos', $lancamento->origem);
        $this->assertSame('22.00', (string) $lancamento->valor);

        // Rodar de novo não duplica.
        $this->artisan('app:lancar-vendas-plano-contas')->assertSuccessful();
        $this->assertSame(1, \App\Models\LancamentoPlanoConta::where('venda_id', $venda->id)->count());
    }

    public function test_fechamento_do_caixa_mostra_o_esperado_e_exige_motivo_quando_ha_diferenca(): void
    {
        $base = "/pdv/{$this->empresa->slug}";

        // Sem caixa aberto não há o que conferir.
        $this->getJson("$base/caixa-resumo")->assertStatus(422);

        $this->postJson("$base/caixa-abrir", ['valor' => 100])->assertCreated();
        $this->postJson("$base/vendas", [
            'tipo_doc' => 'nao_fiscal', 'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 2]],
        ])->assertCreated();
        $this->postJson("$base/caixa-sangria", ['valor' => 30])->assertCreated();

        // esperado: 100 + 36 (dinheiro) - 30 = 106
        $this->getJson("$base/caixa-resumo")->assertOk()
            ->assertJsonPath('abertura', 100)
            ->assertJsonPath('vendas_dinheiro', 36)
            ->assertJsonPath('sangrias', 30)
            ->assertJsonPath('saldo_esperado', 106);

        // Diferença sem motivo -> recusa e o caixa continua aberto.
        $this->postJson("$base/caixa-fechar", ['valor' => 100])->assertStatus(422);
        $this->getJson("$base/caixa-status")->assertJsonPath('status', 'aberto');

        // Valor certo fecha sem precisar de motivo.
        $this->postJson("$base/caixa-fechar", ['valor' => 106])->assertCreated();
        $this->getJson("$base/caixa-status")->assertJsonPath('status', 'fechado');
    }

    public function test_agenda_sem_custo_usa_o_custo_padrao_da_empresa(): void
    {
        $admin = User::create([
            'name' => 'Admin Agenda', 'email' => 'admin-agenda@pdv-teste.com', 'password' => bcrypt('senha-teste'),
            'empresa_id' => $this->empresa->id, 'perfil' => 'admin',
        ]);
        $this->actingAs($admin);
        $dash = "/dashboard/{$this->empresa->slug}";

        $this->putJson("$dash/config-operacional", [
            'estoque_permite_negativo' => false, 'pdv_impressao_direta' => false,
            'pdv_caixa_pode_cancelar' => false, 'custo_visita_padrao' => 35,
        ])->assertOk()->assertJsonPath('custo_visita_padrao', '35.00');

        $horario = ['data_hora' => now()->addDays(3)->toIso8601String(), 'vagas_total' => 10, 'valor_visita' => 79.90];

        // Sem custo -> usa o padrão; com custo informado -> respeita o informado (inclusive zero).
        $semCusto = $this->postJson("$dash/visitas", $horario)->assertCreated();
        $this->assertSame('35.00', (string) AgendaVisitacao::find($semCusto->json('id'))->custo_visita);
        $comCusto = $this->postJson("$dash/visitas", $horario + ['custo_visita' => 20])->assertCreated();
        $this->assertSame('20.00', (string) AgendaVisitacao::find($comCusto->json('id'))->custo_visita);
        $zero = $this->postJson("$dash/visitas", $horario + ['custo_visita' => 0])->assertCreated();
        $this->assertSame('0.00', (string) AgendaVisitacao::find($zero->json('id'))->custo_visita);

        // Editar com custo em branco não apaga o custo já gravado.
        $this->putJson("$dash/visitas/{$comCusto->json('id')}", ['valor_visita' => 89.90, 'custo_visita' => null])->assertOk();
        $this->assertSame('20.00', (string) AgendaVisitacao::find($comCusto->json('id'))->custo_visita);
    }

    public function test_relatorios_ignoram_vendas_anteriores_ao_inicio_da_operacao(): void
    {
        $base = "/pdv/{$this->empresa->slug}";
        $venda = fn () => $this->postJson("$base/vendas", [
            'tipo_doc' => 'nao_fiscal', 'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 1]],
        ])->assertCreated()->json('id');

        $antiga = $venda();
        $recente = $venda();
        \App\Models\Venda::whereKey($antiga)->update(['data_venda' => '2026-10-02 15:00:00']);

        $admin = User::create([
            'name' => 'Admin Inicio', 'email' => 'admin-inicio@pdv-teste.com', 'password' => bcrypt('senha-teste'),
            'empresa_id' => $this->empresa->id, 'perfil' => 'admin',
        ]);
        $this->actingAs($admin);
        $url = "/dashboard/{$this->empresa->slug}/vendas-relatorio";

        // Sem início da operação: as duas vendas aparecem.
        $this->getJson($url)->assertOk()->assertJsonPath('totais.vendas', 2);

        // Com início em 09/10: só a recente, mesmo pedindo um período maior.
        $this->empresa->update(['operacao_inicio' => '2026-10-09']);
        \App\Models\Venda::whereKey($recente)->update(['data_venda' => '2026-10-10 15:00:00']);
        $this->actingAs(User::find($admin->id));
        $resposta = $this->getJson($url.'?data_inicio=2026-09-01')->assertOk();
        $resposta->assertJsonPath('totais.vendas', 1);
        $resposta->assertJsonPath('linhas.0.id', $recente);
        $this->getJson("/dashboard/{$this->empresa->slug}/itens-vendidos-relatorio?data_inicio=2026-09-01")
            ->assertOk()->assertJsonPath('totais.itens', 1);
    }

    public function test_alertas_avisam_cortesia_desconto_alto_cancelamento_diferenca_e_sangria(): void
    {
        $base = "/pdv/{$this->empresa->slug}";
        $dash = "/dashboard/{$this->empresa->slug}";
        $venda = fn (array $extra = []) => $this->postJson("$base/vendas", array_merge([
            'tipo_doc' => 'nao_fiscal', 'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 2]],
        ], $extra))->assertCreated()->json('id');

        $desconto50 = DescontoPdv::create([
            'empresa_id' => $this->empresa->id, 'descricao' => '50% Produtos', 'percentual' => 50, 'aplica_em' => 'produtos', 'ativo' => true,
        ]);
        $desconto10 = DescontoPdv::create([
            'empresa_id' => $this->empresa->id, 'descricao' => '10% Produtos', 'percentual' => 10, 'aplica_em' => 'produtos', 'ativo' => true,
        ]);

        $venda();                                                                         // normal: sem alerta
        $venda(['desconto_pdv_id' => $desconto10->id, 'motivo_desconto' => 'Cliente fiel']); // 10% < 30%: sem alerta
        $alto = $venda(['desconto_pdv_id' => $desconto50->id, 'motivo_desconto' => 'Parceria']); // 50% >= 30%
        $cortesia = $venda(['cortesia' => true, 'motivo_desconto' => 'Brinde']);

        $this->postJson("$base/caixa-abrir", ['valor' => 500])->assertCreated();
        $this->postJson("$base/caixa-sangria", ['valor' => 50])->assertCreated();   // < 200: sem alerta
        $this->postJson("$base/caixa-sangria", ['valor' => 250])->assertCreated();  // >= 200: alerta
        $esperado = $this->getJson("$base/caixa-resumo")->assertOk()->json('saldo_esperado');
        $this->postJson("$base/caixa-fechar", ['valor' => $esperado - 2, 'observacao' => 'troco'])->assertCreated(); // falta de R$ 2 < 5: sem alerta

        $admin = User::create([
            'name' => 'Admin Alertas', 'email' => 'admin-alertas@pdv-teste.com', 'password' => bcrypt('senha-teste'),
            'empresa_id' => $this->empresa->id, 'perfil' => 'admin',
        ]);
        $this->actingAs($admin);
        \App\Models\Venda::find($alto)->update(['status_pagamento' => 'pago']); // garante venda paga para o cancelamento
        $this->postJson("$base/vendas/{$alto}/cancelar", ['motivo' => 'Cliente desistiu da compra'])->assertOk();

        $resposta = $this->getJson("$dash/alertas")->assertOk();
        $tipos = collect($resposta->json('alertas'))->pluck('tipo')->sort()->values()->all();
        $this->assertSame(['cancelamento', 'cortesia', 'desconto', 'sangria'], $tipos);
        $resposta->assertJsonPath('nao_lidas', 4);

        // Marcar como lidas zera o contador; o perfil caixa não vê alertas.
        $this->postJson("$dash/alertas/marcar-lidas")->assertOk()->assertJsonPath('marcadas', 4);
        $this->getJson("$dash/alertas")->assertJsonPath('nao_lidas', 0);
        $this->actingAs($this->usuario);
        $this->getJson("$dash/alertas")->assertForbidden();

        $this->assertNotNull($cortesia);
    }

    public function test_relatorios_podem_ser_separados_por_pdv_e_loja_online(): void
    {
        $this->produto->update(['preco_custo' => 7.00]);

        // Venda do balcão (PDV) e venda da loja online, as duas pagas e lançadas no plano de contas.
        $pdv = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal', 'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 1]],
        ])->assertCreated()->json('id');

        $loja = \App\Models\Venda::create([
            'empresa_id' => $this->empresa->id, 'canal' => 'site', 'tipo_doc' => 'nao_fiscal',
            'status_pagamento' => 'pago', 'valor_total' => 36.00,
        ]);
        \App\Models\ItemVenda::create([
            'empresa_id' => $this->empresa->id, 'venda_id' => $loja->id, 'produto_id' => $this->produto->id,
            'quantidade' => 2, 'valor_unitario' => 18.00, 'valor_total' => 36.00,
        ]);
        app(\App\Services\Vendas\LancamentoVendaService::class)->registrar($loja);

        $admin = User::create([
            'name' => 'Admin Canal', 'email' => 'admin-canal@pdv-teste.com', 'password' => bcrypt('senha-teste'),
            'empresa_id' => $this->empresa->id, 'perfil' => 'admin',
        ]);
        $this->actingAs($admin);
        $dash = "/dashboard/{$this->empresa->slug}";

        // Sem filtro: as duas, com a separação por canal nos totais.
        $todos = $this->getJson("$dash/vendas-relatorio")->assertOk();
        $todos->assertJsonPath('totais.vendas', 2);
        $todos->assertJsonPath('por_canal.pdv.vendas', 1);
        $todos->assertJsonPath('por_canal.pdv.valor_total', 18);
        $todos->assertJsonPath('por_canal.site.vendas', 1);
        $todos->assertJsonPath('por_canal.site.valor_total', 36);

        // Filtro por canal: vendas, itens vendidos e resultado.
        $this->getJson("$dash/vendas-relatorio?canal=pdv")->assertOk()
            ->assertJsonPath('totais.vendas', 1)->assertJsonPath('linhas.0.id', $pdv);
        $this->getJson("$dash/vendas-relatorio?canal=site")->assertOk()
            ->assertJsonPath('totais.vendas', 1)->assertJsonPath('linhas.0.id', $loja->id);
        $this->getJson("$dash/itens-vendidos-relatorio?canal=site")->assertOk()->assertJsonPath('totais.quantidade', 2);

        // receita bruta (venda cheia): PDV 18, loja 36
        $resultado = $this->getJson("$dash/resultado-relatorio")->assertOk();
        $resultado->assertJsonPath('total_receitas', 54);
        $resultado->assertJsonPath('por_canal.pdv', 18);
        $resultado->assertJsonPath('por_canal.site', 36);
        $this->getJson("$dash/resultado-relatorio?canal=site")->assertOk()
            ->assertJsonPath('total_receitas', 36)->assertJsonPath('por_canal.pdv', 0);
    }

    public function test_alerta_vai_tambem_para_o_whatsapp_do_administrador_quando_informado(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $base = "/pdv/{$this->empresa->slug}";
        $dash = "/dashboard/{$this->empresa->slug}";
        $cortesia = fn () => $this->postJson("$base/vendas", [
            'tipo_doc' => 'nao_fiscal', 'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 1]],
            'cortesia' => true, 'motivo_desconto' => 'Brinde',
        ])->assertCreated();

        // Sem WhatsApp cadastrado: o alerta fica só no painel.
        $cortesia();
        \Illuminate\Support\Facades\Queue::assertNotPushed(\App\Jobs\EnviarAlertaWhatsappJob::class);

        // Com WhatsApp (guarda só os dígitos): o alerta também vai para o celular.
        $admin = User::create([
            'name' => 'Admin Zap', 'email' => 'admin-zap@pdv-teste.com', 'password' => bcrypt('senha-teste'),
            'empresa_id' => $this->empresa->id, 'perfil' => 'admin',
        ]);
        $this->actingAs($admin);
        $this->putJson("$dash/config-operacional", [
            'estoque_permite_negativo' => false, 'pdv_impressao_direta' => false,
            'pdv_caixa_pode_cancelar' => false, 'alerta_whatsapp' => '(11) 99999-8888',
        ])->assertOk()->assertJsonPath('alerta_whatsapp', '11999998888');

        $this->actingAs(User::find($this->usuario->id));
        $cortesia();
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\EnviarAlertaWhatsappJob::class, 1);

        // O job manda a mensagem (provedor simulado) e registra em notificacoes, sem cliente.
        $alerta = \App\Models\Alerta::latest('id')->first();
        (new \App\Jobs\EnviarAlertaWhatsappJob($alerta->id))->handle(app(\App\Services\Notificacao\NotificacaoService::class));
        $envio = \App\Models\Notificacao::latest('id')->first();
        // O parâmetro guarda só DDD + número; o envio em si acrescenta o DDI 55.
        $this->assertSame('5511999998888', $envio->telefone);
        $this->assertNull($envio->cliente_id);
        $this->assertStringContainsString('Cortesia', $envio->mensagem);

        // Envio confirmado (provedor simulado sempre responde "enviado") marca o alerta.
        $this->assertNotNull($alerta->fresh()->whatsapp_enviado_em);
    }

    public function test_cortesia_dispensa_a_forma_de_pagamento_mas_venda_comum_continua_exigindo(): void
    {
        $base = "/pdv/{$this->empresa->slug}";
        $corpo = [
            'tipo_doc' => 'nao_fiscal', 'atendente_id' => $this->atendentePadrao->id,
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 1]],
        ];

        // Venda comum sem forma de pagamento: recusada.
        $this->postJson("$base/vendas", $corpo)->assertStatus(422)->assertJsonValidationErrors('pagamentos');

        // Cortesia sem forma de pagamento: vale, fica R$ 0,00 e sem forma gravada (mesmo que venha uma).
        $semForma = $this->postJson("$base/vendas", $corpo + ['cortesia' => true, 'motivo_desconto' => 'Brinde'])->assertCreated();
        $semForma->assertJsonPath('valor_total', '0.00');
        $this->assertNull(\App\Models\Venda::find($semForma->json('id'))->forma_pagamento_id);

        $comForma = $this->postJson("$base/vendas", $corpo + [
            'cortesia' => true, 'motivo_desconto' => 'Brinde', 'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
        ])->assertCreated();
        $this->assertNull(\App\Models\Venda::find($comForma->json('id'))->forma_pagamento_id);

        // Cortesia com `pagamentos: []` (array vazio, do jeito que a tela sempre manda o
        // campo): não pode cair na regra de "pelo menos 1 pagamento" só porque o campo existe.
        $this->postJson("$base/vendas", $corpo + ['cortesia' => true, 'motivo_desconto' => 'Brinde', 'pagamentos' => []])
            ->assertCreated()
            ->assertJsonPath('valor_total', '0.00');

        // Extrato do caixa mostra a cortesia como "Cortesia" (não como forma não informada).
        $this->postJson("$base/caixa-abrir", ['valor' => 10])->assertCreated();
        $this->postJson("$base/vendas", $corpo + ['cortesia' => true, 'motivo_desconto' => 'Brinde'])->assertCreated();
        $this->get("$base/caixa-extrato-impressao")->assertOk()->assertSee('Cortesia')->assertDontSee('Não informada');
    }

    public function test_lista_de_visitas_pagas_traz_so_pedidos_pagos_com_visita_hoje(): void
    {
        $visita = Produto::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Visita guiada', 'tipo' => 'agendamento', 'preco_venda' => 50.00,
        ]);
        $agenda = AgendaVisitacao::create([
            'empresa_id' => $this->empresa->id, 'produto_id' => $visita->id, 'data_hora' => now(),
            'vagas_total' => 10, 'vagas_reservadas' => 3, 'status' => 'aberta', 'valor_visita' => 50.00,
        ]);

        $criar = function (string $canal, string $status, string $nomeCliente) use ($agenda, $visita) {
            $cli = \App\Models\Cliente::create(['empresa_id' => $this->empresa->id, 'nome' => $nomeCliente]);
            $venda = \App\Models\Venda::create([
                'empresa_id' => $this->empresa->id, 'cliente_id' => $cli->id, 'canal' => $canal,
                'tipo_doc' => 'nao_fiscal', 'status_pagamento' => $status, 'valor_total' => 100.00,
            ]);
            \App\Models\ItemVenda::create([
                'empresa_id' => $this->empresa->id, 'venda_id' => $venda->id, 'produto_id' => $visita->id,
                'agenda_visitacao_id' => $agenda->id, 'quantidade' => 2, 'valor_unitario' => 50.00, 'valor_total' => 100.00,
            ]);

            return $venda;
        };

        $paga = $criar('site', 'pago', 'Cliente Pago Site');
        $criar('site', 'pendente', 'Cliente Pendente');
        $criar('pdv', 'pago', 'Cliente Balcao');

        $this->get("/pdv/{$this->empresa->slug}/visitas-pagas")
            ->assertOk()
            ->assertSee('Cliente Pago Site')
            ->assertSee('R$ 100,00')
            ->assertSee('Cliente Balcao')
            ->assertDontSee('Cliente Pendente');

        $this->assertNotNull($paga->id);
    }

    /**
     * Pagamento misto: a mesma venda paga metade em dinheiro, metade no cartão.
     * Só a parcela em dinheiro pode entrar no caixa físico; a venda fica sem
     * forma_pagamento_id única (2+ formas usadas) mas com 2 linhas em
     * venda_pagamentos, e o resumo do turno mostra cada forma separada.
     */
    public function test_pagamento_misto_divide_entre_formas_e_so_lanca_a_parte_dinheiro_no_caixa(): void
    {
        $base = "/pdv/{$this->empresa->slug}";
        $cartao = FormaPagamento::create([
            'empresa_id' => $this->empresa->id, 'descricao' => 'Cartão de Débito', 'tipo' => 'cartao_debito', 'codigo_tpag' => '04', 'ativo' => true,
        ]);

        $this->postJson("$base/caixa-abrir", ['valor' => 100])->assertCreated();

        // 2 x R$ 18 = 36: metade dinheiro, metade cartão
        $resp = $this->postJson("$base/vendas", [
            'tipo_doc' => 'nao_fiscal', 'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [
                ['forma_pagamento_id' => $this->formaPagamentoPadrao->id, 'valor' => 18, 'valor_recebido' => 20],
                ['forma_pagamento_id' => $cartao->id, 'valor' => 18],
            ],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 2]],
        ])->assertCreated();

        $vendaId = $resp->json('id');
        $venda = \App\Models\Venda::find($vendaId);
        $this->assertNull($venda->forma_pagamento_id);

        $pagamentos = \App\Models\VendaPagamento::where('venda_id', $vendaId)->orderBy('forma_pagamento_id')->get();
        $this->assertCount(2, $pagamentos);

        // Só a parcela em dinheiro (18) entra no caixa, não os 36 inteiros.
        $this->get("$base/caixa-extrato-impressao")
            ->assertOk()
            ->assertSee('Cartão de Débito')
            ->assertSee('Dinheiro')
            ->assertSee('R$ 118,00'); // esperado: 100 abertura + 18 dinheiro
    }

    public function test_pagamento_misto_recusa_quando_soma_nao_bate_com_o_total(): void
    {
        $base = "/pdv/{$this->empresa->slug}";
        $cartao = FormaPagamento::create([
            'empresa_id' => $this->empresa->id, 'descricao' => 'Cartão de Crédito', 'tipo' => 'cartao_credito', 'codigo_tpag' => '03', 'ativo' => true,
        ]);

        // Total real é 36, mas a soma das formas é só 20.
        $resp = $this->postJson("$base/vendas", [
            'tipo_doc' => 'nao_fiscal', 'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [
                ['forma_pagamento_id' => $this->formaPagamentoPadrao->id, 'valor' => 10],
                ['forma_pagamento_id' => $cartao->id, 'valor' => 10],
            ],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 2]],
        ]);

        $resp->assertStatus(422);
        $this->assertStringContainsString('não bate com o total', $resp->json('message'));
    }

    public function test_venda_na_carteira_exige_cliente_e_gera_conta_a_receber_em_15_dias(): void
    {
        $base = "/pdv/{$this->empresa->slug}";
        $carteira = FormaPagamento::create([
            'empresa_id' => $this->empresa->id, 'descricao' => 'Carteira', 'tipo' => 'carteira', 'codigo_tpag' => '99', 'ativo' => true,
        ]);

        $semCliente = $this->postJson("$base/vendas", [
            'tipo_doc' => 'nao_fiscal', 'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $carteira->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 1]],
        ]);
        $semCliente->assertStatus(422);
        $this->assertStringContainsString('Informe o cliente', $semCliente->json('message'));

        $resp = $this->postJson("$base/vendas", [
            'tipo_doc' => 'nao_fiscal', 'atendente_id' => $this->atendentePadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $carteira->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 1]],
            'cliente' => ['nome' => 'Fabiano'],
        ]);
        $resp->assertStatus(201);

        $venda = Venda::findOrFail($resp->json('id'));
        $conta = \App\Models\ContaReceber::where('venda_id', $venda->id)->first();

        $this->assertNotNull($conta);
        $this->assertSame($venda->cliente_id, $conta->cliente_id);
        $this->assertEquals(18.00, $conta->valor);
        $this->assertSame('em_aberto', $conta->status);
        $this->assertTrue($conta->vencimento->isSameDay(now()->addDays(15)));
    }

    public function test_comissao_do_atendente_e_independente_para_produtos_e_visitas(): void
    {
        $atendente = Atendente::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Atendente Comissionado', 'ativo' => true,
            'comissao_produtos_ativa' => true, 'percentual_comissao_produtos' => 10,
            'comissao_visitas_ativa' => false, 'percentual_comissao_visitas' => 20,
        ]);

        // Só produto: comissão de produtos (10%) entra, visitas (desligada) não teria efeito aqui.
        $respProduto = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $atendente->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'itens' => [['produto_id' => $this->produto->id, 'quantidade' => 1]], // R$ 18,00
        ]);
        $respProduto->assertCreated();
        $respProduto->assertJsonPath('comissao_atendente', '1.80'); // 10% de 18

        // Visita: comissão de visitas está desligada, não deve gerar nada mesmo com percentual cadastrado.
        $agenda = AgendaVisitacao::create([
            'empresa_id' => $this->empresa->id, 'data_hora' => now()->addDay(),
            'vagas_total' => 5, 'vagas_reservadas' => 0, 'status' => 'aberta', 'valor_visita' => 60.00,
        ]);
        $respVisita = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $atendente->id,
            'vendedor_id' => $this->vendedorPadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'agenda_visitacao_id' => $agenda->id,
            'agenda_quantidade' => 1,
        ]);
        $respVisita->assertCreated();
        $respVisita->assertJsonPath('comissao_atendente', null);

        // Liga a comissão de visitas e confere que passa a valer (20% de 60).
        $atendente->update(['comissao_visitas_ativa' => true]);
        $agenda2 = AgendaVisitacao::create([
            'empresa_id' => $this->empresa->id, 'data_hora' => now()->addDay(),
            'vagas_total' => 5, 'vagas_reservadas' => 0, 'status' => 'aberta', 'valor_visita' => 60.00,
        ]);
        $respVisitaComComissao = $this->postJson("/pdv/{$this->empresa->slug}/vendas", [
            'tipo_doc' => 'nao_fiscal',
            'atendente_id' => $atendente->id,
            'vendedor_id' => $this->vendedorPadrao->id,
            'pagamentos' => [['forma_pagamento_id' => $this->formaPagamentoPadrao->id]],
            'agenda_visitacao_id' => $agenda2->id,
            'agenda_quantidade' => 1,
        ]);
        $respVisitaComComissao->assertCreated();
        $respVisitaComComissao->assertJsonPath('comissao_atendente', '12.00'); // 20% de 60
    }
}
