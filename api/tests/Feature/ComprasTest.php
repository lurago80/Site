<?php

namespace Tests\Feature;

use App\Models\Compra;
use App\Models\ContaPagar;
use App\Models\Empresa;
use App\Models\LancamentoPlanoConta;
use App\Models\Fornecedor;
use App\Models\Plano;
use App\Models\Produto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithTenantContext;
use Tests\TestCase;

/**
 * Módulo de entrada de notas / compras: registro manual ou importação de
 * XML de NFe, conferência/vínculo de itens a produtos, confirmação (baixa
 * reversa de estoque + lançamento automático em contas a pagar) e
 * cancelamento (estorno de estoque se já confirmada).
 */
class ComprasTest extends TestCase
{
    use InteractsWithTenantContext, RefreshDatabase;

    private Empresa $empresa;

    private User $admin;

    private Fornecedor $fornecedor;

    private Produto $produto;

    protected function setUp(): void
    {
        parent::setUp();

        $this->asSuperAdmin();
        $plano = Plano::create(['nome' => 'Completo', 'valor_mensal' => 299.90]);

        $this->empresa = Empresa::create([
            'razao_social' => 'Empresa Compras Teste', 'cnpj' => '66.666.666/0001-66',
            'slug' => 'compras-teste', 'plano_id' => $plano->id, 'status' => 'ativa',
        ]);

        $this->admin = User::create([
            'name' => 'Admin Teste', 'email' => 'admin@compras-teste.com',
            'password' => bcrypt('senha-teste'), 'empresa_id' => $this->empresa->id, 'perfil' => 'admin',
        ]);

        $this->asEmpresa($this->empresa->id);

        $this->fornecedor = Fornecedor::create([
            'empresa_id' => $this->empresa->id, 'razao_social' => 'Fornecedor Teste', 'cnpj' => '11.111.111/0001-11',
        ]);

        $this->produto = Produto::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Produto Teste', 'tipo' => 'fisico',
            'preco_venda' => 20, 'preco_custo' => 10, 'estoque_atual' => 5, 'ativo' => true,
        ]);
    }

    public function test_admin_registra_entrada_manual_com_itens(): void
    {
        $response = $this->actingAs($this->admin)->postJson("/dashboard/{$this->empresa->slug}/compras", [
            'fornecedor_id' => $this->fornecedor->id,
            'numero_nota' => '1001',
            'valor_frete' => 10,
            'valor_desconto' => 5,
            'itens' => [
                ['produto_id' => $this->produto->id, 'quantidade' => 3, 'valor_unitario' => 12],
            ],
        ]);

        $response->assertCreated();
        $this->assertEquals(36.0, $response->json('valor_produtos'));
        $this->assertEquals(41.0, $response->json('valor_total')); // 36 + 10 - 5
        $this->assertEquals('pendente', $response->json('status'));
    }

    public function test_edita_vencimento_de_compra_pendente_e_usa_no_contas_a_pagar(): void
    {
        $compra = $this->registrarCompraManual();
        $this->assertNull($compra->vencimento_conta_pagar);

        $edicao = $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}", [
                'vencimento_conta_pagar' => '2026-11-22',
            ]);
        $edicao->assertOk();
        $this->assertSame('2026-11-22', substr($edicao->json('vencimento_conta_pagar'), 0, 10));

        $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/confirmar")
            ->assertOk();

        $this->assertDatabaseHas('contas_pagar', [
            'empresa_id' => $this->empresa->id,
            'fornecedor_id' => $this->fornecedor->id,
            'vencimento' => '2026-11-22',
        ]);
    }

    public function test_edita_quantidade_e_valor_de_item_de_compra_pendente_e_recalcula_totais(): void
    {
        $compra = $this->registrarCompraManual(); // 3 x 12 = 36, sem frete/desconto
        $item = $compra->itens->first();

        $edicao = $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/itens/{$item->id}", [
                'quantidade' => 5, 'valor_unitario' => 10,
            ]);
        $edicao->assertOk();
        $this->assertEquals(50.0, (float) $edicao->json('valor_total'));

        $compraAtualizada = $this->actingAs($this->admin)
            ->getJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}");
        $compraAtualizada->assertJsonPath('valor_produtos', '50.00');
        $compraAtualizada->assertJsonPath('valor_total', '50.00'); // 5 x 10, sem frete/desconto

        $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/confirmar")
            ->assertOk();
        $this->assertEquals(10.0, $this->produto->fresh()->estoque_atual); // 5 + 5 (quantidade corrigida)

        // Depois de confirmada, o item ainda pode ser editado: a diferença de
        // quantidade ajusta o estoque e o custo do produto é atualizado.
        $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/itens/{$item->id}", ['quantidade' => 3, 'valor_unitario' => 20])
            ->assertOk();
        $this->assertEquals(8.0, $this->produto->fresh()->estoque_atual); // 10 - 2 (quantidade corrigida de 5 para 3)
        $this->assertEquals(20.0, $this->produto->fresh()->preco_custo);

        $compraAtualizada = $this->actingAs($this->admin)
            ->getJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}");
        $compraAtualizada->assertJsonPath('valor_total', '60.00'); // 3 x 20

        $this->assertDatabaseHas('contas_pagar', [
            'empresa_id' => $this->empresa->id,
            'compra_id' => $compra->id,
            'valor' => '60.00',
            'status' => 'em_aberto',
        ]);
    }

    public function test_compra_confirmada_permite_editar_todos_os_campos_e_sincroniza_o_contas_a_pagar(): void
    {
        $compra = $this->registrarCompraManual();
        $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/confirmar");

        $edicao = $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}", [
                'numero_nota' => '9999',
                'vencimento_conta_pagar' => '2026-11-22',
            ]);
        $edicao->assertOk();
        $edicao->assertJsonPath('numero_nota', '9999');

        $this->assertDatabaseHas('contas_pagar', [
            'empresa_id' => $this->empresa->id,
            'compra_id' => $compra->id,
            'vencimento' => '2026-11-22',
        ]);

        // O lançamento no plano de contas (001.018) entra pela data de emissão/entrada
        // da nota, não pelo vencimento - corrigir o vencimento não deve mover o lançamento.
        $this->assertSame(
            $compra->fresh()->data_entrada->toDateString(),
            LancamentoPlanoConta::where('compra_id', $compra->id)->value('data')->toDateString()
        );
    }

    public function test_compra_confirmada_com_contas_a_pagar_ja_pago_nao_permite_alterar_valores(): void
    {
        $compra = $this->registrarCompraManual();
        $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/confirmar");
        $item = $compra->itens->first();

        ContaPagar::where('compra_id', $compra->id)->update(['status' => 'pago']);

        $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}", ['valor_frete' => 10])
            ->assertStatus(422);

        $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/itens/{$item->id}", ['quantidade' => 1])
            ->assertStatus(422);

        // Campos que não afetam o valor continuam editáveis mesmo com o contas a pagar pago.
        $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}", ['numero_nota' => '9999'])
            ->assertOk();
    }

    public function test_compra_confirmada_permite_trocar_o_fornecedor_e_sincroniza_o_contas_a_pagar(): void
    {
        $compra = $this->registrarCompraManual();
        $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/confirmar");

        $outroFornecedor = Fornecedor::create([
            'empresa_id' => $this->empresa->id, 'razao_social' => 'Outro Fornecedor', 'cnpj' => '22.222.222/0001-22',
        ]);

        $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}", ['fornecedor_id' => $outroFornecedor->id])
            ->assertOk()
            ->assertJsonPath('fornecedor_id', $outroFornecedor->id);

        $this->assertDatabaseHas('contas_pagar', [
            'compra_id' => $compra->id,
            'fornecedor_id' => $outroFornecedor->id,
        ]);

        // Com o contas a pagar já pago, trocar o fornecedor (afeta o financeiro) é bloqueado.
        ContaPagar::where('compra_id', $compra->id)->update(['status' => 'pago']);
        $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}", ['fornecedor_id' => $this->fornecedor->id])
            ->assertStatus(422);
    }

    public function test_vincula_item_pela_primeira_vez_numa_compra_ja_confirmada_soma_o_estoque(): void
    {
        // Reproduz o bug real da nota 33512: um item de uma compra já
        // confirmada estava com produto_id nulo (nunca foi vinculado - não
        // deveria acontecer no fluxo normal, já que confirmar() exige vínculo,
        // mas aconteceu em produção) e, ao ser vinculado depois, o estoque
        // nunca era somado porque o código só tratava o caso de troca
        // (produto antigo -> novo), não o de primeira vinculação.
        $compra = $this->registrarCompraManual(); // 3 x 12
        $item = $compra->itens->first();
        $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/confirmar");
        $item->update(['produto_id' => null]);

        $produtoCorreto = Produto::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Produto Correto', 'tipo' => 'fisico',
            'preco_venda' => 20, 'preco_custo' => 0, 'estoque_atual' => 0, 'ativo' => true,
        ]);

        app(\App\Services\Compras\CompraService::class)->vincularItem($item, $produtoCorreto->id, null);

        $this->assertEquals(3.0, $produtoCorreto->fresh()->estoque_atual);
        $this->assertEquals(12.0, $produtoCorreto->fresh()->preco_custo);
    }

    public function test_troca_produto_de_item_ja_vinculado_numa_compra_confirmada_transfere_o_estoque(): void
    {
        $compra = $this->registrarCompraManual(); // 3 x 12
        $item = $compra->itens->first();
        $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/confirmar");
        $this->assertEquals(8.0, $this->produto->fresh()->estoque_atual); // 5 + 3

        $outroProduto = Produto::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Outro Produto', 'tipo' => 'fisico',
            'preco_venda' => 30, 'preco_custo' => 15, 'estoque_atual' => 2, 'ativo' => true,
        ]);

        $troca = $this->actingAs($this->admin)->putJson(
            "/dashboard/{$this->empresa->slug}/compras/{$compra->id}/itens/{$item->id}/vincular",
            ['produto_id' => $outroProduto->id],
        );
        $troca->assertOk();

        $this->assertEquals(5.0, $this->produto->fresh()->estoque_atual); // 8 - 3 (estornado)
        $this->assertEquals(5.0, $outroProduto->fresh()->estoque_atual); // 2 + 3 (transferido)
        $this->assertEquals(12.0, $outroProduto->fresh()->preco_custo); // custo do item (12)
    }

    public function test_troca_produto_de_item_bloqueada_se_contas_a_pagar_ja_pago(): void
    {
        $compra = $this->registrarCompraManual();
        $item = $compra->itens->first();
        $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/confirmar");
        ContaPagar::where('compra_id', $compra->id)->update(['status' => 'pago']);

        $outroProduto = Produto::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Outro Produto 2', 'tipo' => 'fisico',
            'preco_venda' => 30, 'preco_custo' => 15, 'estoque_atual' => 2, 'ativo' => true,
        ]);

        $this->actingAs($this->admin)->putJson(
            "/dashboard/{$this->empresa->slug}/compras/{$compra->id}/itens/{$item->id}/vincular",
            ['produto_id' => $outroProduto->id],
        )->assertStatus(422);
    }

    public function test_exclui_item_de_compra_pendente_e_recalcula_totais(): void
    {
        $compra = $this->registrarCompraManual(); // 3 x 12 = 36
        $item = $compra->itens->first();

        $this->actingAs($this->admin)
            ->deleteJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/itens/{$item->id}")
            ->assertOk()
            ->assertJsonPath('valor_produtos', '0.00')
            ->assertJsonPath('valor_total', '0.00');

        $this->assertDatabaseMissing('itens_compra', ['id' => $item->id]);
    }

    public function test_exclui_item_de_compra_confirmada_estorna_estoque_e_sincroniza_contas_a_pagar(): void
    {
        $compra = $this->registrarCompraManual(); // 3 x 12 = 36
        $item = $compra->itens->first();
        $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/confirmar");
        $this->assertEquals(8.0, $this->produto->fresh()->estoque_atual); // 5 + 3

        $exclusao = $this->actingAs($this->admin)
            ->deleteJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/itens/{$item->id}");
        $exclusao->assertOk()->assertJsonPath('valor_total', '0.00');

        $this->assertEquals(5.0, $this->produto->fresh()->estoque_atual); // 8 - 3 (estornado)
        $this->assertDatabaseMissing('itens_compra', ['id' => $item->id]);
        $this->assertDatabaseHas('contas_pagar', [
            'compra_id' => $compra->id,
            'valor' => '0.00',
        ]);
    }

    public function test_exclusao_de_item_bloqueada_se_contas_a_pagar_ja_pago(): void
    {
        $compra = $this->registrarCompraManual();
        $item = $compra->itens->first();
        $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/confirmar");
        ContaPagar::where('compra_id', $compra->id)->update(['status' => 'pago']);

        $this->actingAs($this->admin)
            ->deleteJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/itens/{$item->id}")
            ->assertStatus(422);

        $this->assertDatabaseHas('itens_compra', ['id' => $item->id]);
    }

    public function test_confirmar_compra_manual_incrementa_estoque_e_gera_conta_a_pagar(): void
    {
        $compra = $this->registrarCompraManual();

        $response = $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/confirmar");

        $response->assertOk()->assertJsonPath('status', 'confirmada');

        $this->assertEquals(8.0, $this->produto->fresh()->estoque_atual); // 5 + 3
        $this->assertDatabaseHas('contas_pagar', [
            'empresa_id' => $this->empresa->id,
            'fornecedor_id' => $this->fornecedor->id,
            'valor' => $compra->fresh()->valor_total,
            'status' => 'em_aberto',
        ]);
    }

    public function test_vencimento_informado_na_entrada_manual_vale_para_o_contas_a_pagar(): void
    {
        $response = $this->actingAs($this->admin)->postJson("/dashboard/{$this->empresa->slug}/compras", [
            'fornecedor_id' => $this->fornecedor->id,
            'data_entrada' => '2026-10-23',
            'vencimento_conta_pagar' => '2026-11-22',
            'itens' => [
                ['produto_id' => $this->produto->id, 'quantidade' => 3, 'valor_unitario' => 12],
            ],
        ]);
        $response->assertCreated();
        $compra = Compra::find($response->json('id'));

        $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/confirmar")
            ->assertOk();

        $this->assertDatabaseHas('contas_pagar', [
            'empresa_id' => $this->empresa->id,
            'fornecedor_id' => $this->fornecedor->id,
            'vencimento' => '2026-11-22',
        ]);
    }

    public function test_sem_vencimento_informado_contas_a_pagar_usa_a_data_de_entrada(): void
    {
        $compra = $this->registrarCompraManual();
        $this->assertNull($compra->vencimento_conta_pagar);

        $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/confirmar")
            ->assertOk();

        $this->assertDatabaseHas('contas_pagar', [
            'empresa_id' => $this->empresa->id,
            'fornecedor_id' => $this->fornecedor->id,
            'vencimento' => $compra->fresh()->data_entrada->toDateString(),
        ]);
    }

    public function test_nao_confirma_compra_ja_confirmada(): void
    {
        $compra = $this->registrarCompraManual();
        $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/confirmar");

        $response = $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/confirmar");

        $response->assertStatus(422);
    }

    public function test_cancelar_compra_confirmada_remove_contas_a_pagar_em_aberto(): void
    {
        $compra = $this->registrarCompraManual();
        $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/confirmar");

        $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/cancelar")
            ->assertOk();

        $this->assertDatabaseMissing('contas_pagar', ['compra_id' => $compra->id]);
    }

    public function test_nao_cancela_compra_com_contas_a_pagar_ja_paga(): void
    {
        $compra = $this->registrarCompraManual();
        $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/confirmar");

        ContaPagar::where('compra_id', $compra->id)->update(['status' => 'pago']);

        $response = $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/cancelar");

        $response->assertStatus(422);
        $this->assertSame('confirmada', $compra->fresh()->status);
    }

    public function test_cancelar_compra_confirmada_estorna_estoque(): void
    {
        $compra = $this->registrarCompraManual();
        $this->actingAs($this->admin)->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/confirmar");

        $response = $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/cancelar");

        $response->assertOk()->assertJsonPath('status', 'cancelada');
        $this->assertEquals(5.0, $this->produto->fresh()->estoque_atual); // volta ao valor original
    }

    /**
     * Cenário do bug de divergência de caixa/estoque: produto vendido por
     * variação (ex.: cerveja por sabor/tamanho) - a entrada tem que somar
     * estoque na variação E no produto pai, igual a venda baixa dos dois
     * lados, senão a variação (o que é contado fisicamente) nunca recebe
     * a entrada e fica cada vez mais divergente da contagem real.
     */
    public function test_confirmar_compra_de_variacao_soma_estoque_na_variacao_e_no_pai(): void
    {
        $cerveja = Produto::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Cerveja', 'tipo' => 'fisico',
            'preco_venda' => 10, 'preco_custo' => 5, 'estoque_atual' => 20, 'ativo' => true,
        ]);
        $variacao = $cerveja->variacoes()->create([
            'empresa_id' => $this->empresa->id, 'tamanho' => '600ml', 'estoque_atual' => 8, 'ativo' => true,
        ]);

        $compra = Compra::create([
            'empresa_id' => $this->empresa->id, 'fornecedor_id' => $this->fornecedor->id,
            'tipo_entrada' => 'manual', 'data_entrada' => now()->toDateString(), 'status' => 'pendente',
        ]);
        $compra->itens()->create([
            'empresa_id' => $this->empresa->id, 'produto_id' => $cerveja->id, 'produto_variacao_id' => $variacao->id,
            'quantidade' => 12, 'valor_unitario' => 5, 'valor_total' => 60,
        ]);

        $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/confirmar")
            ->assertOk();

        $this->assertEquals(20, $variacao->fresh()->estoque_atual);
        $this->assertEquals(32, $cerveja->fresh()->estoque_atual);

        $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/compras/{$compra->id}/cancelar")
            ->assertOk();

        $this->assertEquals(8, $variacao->fresh()->estoque_atual);
        $this->assertEquals(20, $cerveja->fresh()->estoque_atual);
    }

    public function test_importar_xml_recusa_nota_com_fornecedor_nao_cadastrado(): void
    {
        $xml = $this->xmlNfeFalso(cnpjEmitente: '99.999.999/0001-99');

        $response = $this->actingAs($this->admin)->post(
            "/dashboard/{$this->empresa->slug}/compras/importar-xml",
            ['xml' => \Illuminate\Http\UploadedFile::fake()->createWithContent('nota.xml', $xml)],
            ['Accept' => 'application/json'],
        );

        $response->assertStatus(422);
    }

    public function test_importar_xml_cria_compra_pendente_com_itens_sem_produto_vinculado(): void
    {
        $xml = $this->xmlNfeFalso(cnpjEmitente: '11111111000111');

        $response = $this->actingAs($this->admin)->post(
            "/dashboard/{$this->empresa->slug}/compras/importar-xml",
            ['xml' => \Illuminate\Http\UploadedFile::fake()->createWithContent('nota.xml', $xml)],
        );

        $response->assertCreated();
        $this->assertEquals('xml', $response->json('tipo_entrada'));

        $compra = Compra::find($response->json('id'));
        $this->assertNull($compra->itens->first()->produto_id);
    }

    public function test_nao_confirma_compra_com_item_sem_produto_vinculado(): void
    {
        $xml = $this->xmlNfeFalso(cnpjEmitente: '11111111000111');
        $importacao = $this->actingAs($this->admin)->post(
            "/dashboard/{$this->empresa->slug}/compras/importar-xml",
            ['xml' => \Illuminate\Http\UploadedFile::fake()->createWithContent('nota.xml', $xml)],
        );

        $response = $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/compras/{$importacao->json('id')}/confirmar");

        $response->assertStatus(422);
    }

    public function test_vincular_item_a_novo_produto_e_depois_confirmar(): void
    {
        $xml = $this->xmlNfeFalso(cnpjEmitente: '11111111000111');
        $importacao = $this->actingAs($this->admin)->post(
            "/dashboard/{$this->empresa->slug}/compras/importar-xml",
            ['xml' => \Illuminate\Http\UploadedFile::fake()->createWithContent('nota.xml', $xml)],
        );

        $compraId = $importacao->json('id');
        $itemId = $importacao->json('itens')[0]['id'];

        $vinculo = $this->actingAs($this->admin)->putJson(
            "/dashboard/{$this->empresa->slug}/compras/{$compraId}/itens/{$itemId}/vincular",
            ['novo_produto' => ['nome' => 'Produto Importado', 'preco_venda' => 15]],
        );
        $vinculo->assertOk();
        $this->assertNotNull($vinculo->json('produto_id'));

        $confirmacao = $this->actingAs($this->admin)
            ->putJson("/dashboard/{$this->empresa->slug}/compras/{$compraId}/confirmar");
        $confirmacao->assertOk()->assertJsonPath('status', 'confirmada');
    }

    private function registrarCompraManual(): Compra
    {
        $response = $this->actingAs($this->admin)->postJson("/dashboard/{$this->empresa->slug}/compras", [
            'fornecedor_id' => $this->fornecedor->id,
            'itens' => [
                ['produto_id' => $this->produto->id, 'quantidade' => 3, 'valor_unitario' => 12],
            ],
        ]);

        return Compra::find($response->json('id'));
    }

    private function xmlNfeFalso(string $cnpjEmitente): string
    {
        $chave = str_pad('', 44, '1');

        return <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <nfeProc>
            <NFe>
                <infNFe Id="NFe{$chave}">
                    <ide>
                        <nNF>555</nNF>
                        <serie>1</serie>
                        <dhEmi>2026-07-28T10:00:00-03:00</dhEmi>
                    </ide>
                    <emit>
                        <CNPJ>{$cnpjEmitente}</CNPJ>
                    </emit>
                    <det>
                        <prod>
                            <cProd>ABC123</cProd>
                            <xProd>Produto do fornecedor</xProd>
                            <NCM>12345678</NCM>
                            <CFOP>5102</CFOP>
                            <cEAN>SEM GTIN</cEAN>
                            <qCom>10</qCom>
                            <vUnCom>7.5000</vUnCom>
                            <vProd>75.00</vProd>
                        </prod>
                    </det>
                    <total>
                        <ICMSTot>
                            <vNF>75.00</vNF>
                        </ICMSTot>
                    </total>
                </infNFe>
            </NFe>
        </nfeProc>
        XML;
    }
}
