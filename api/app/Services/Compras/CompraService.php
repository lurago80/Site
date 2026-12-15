<?php

namespace App\Services\Compras;

use App\Models\Compra;
use App\Models\ContaPagar;
use App\Models\Empresa;
use App\Models\Fornecedor;
use App\Models\ItemCompra;
use App\Models\Produto;
use App\Models\ProdutoVariacao;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Orquestra a entrada de mercadoria (compra): registro manual ou via
 * importação de XML de NFe, baixa reversa de estoque (incremento) e
 * geração automática do lançamento em Contas a Pagar ao confirmar -
 * mesmo padrão do VendaPdvService, na direção inversa.
 */
class CompraService
{
    public function __construct(private readonly LancamentoCompraService $lancamentoCompraService)
    {
    }

    public function registrarManual(Empresa $empresa, array $dados): Compra
    {
        return DB::transaction(function () use ($empresa, $dados) {
            $compra = Compra::create([
                'empresa_id' => $empresa->id,
                'fornecedor_id' => $dados['fornecedor_id'],
                'numero_nota' => $dados['numero_nota'] ?? null,
                'serie_nota' => $dados['serie_nota'] ?? null,
                'tipo_entrada' => 'manual',
                'data_emissao' => $dados['data_emissao'] ?? null,
                'data_entrada' => $dados['data_entrada'] ?? now()->toDateString(),
                'vencimento_conta_pagar' => $dados['vencimento_conta_pagar'] ?? null,
                'valor_frete' => $dados['valor_frete'] ?? 0,
                'valor_desconto' => $dados['valor_desconto'] ?? 0,
                'status' => 'pendente',
            ]);

            $valorProdutos = 0;

            foreach ($dados['itens'] ?? [] as $item) {
                $produto = Produto::findOrFail($item['produto_id']);
                $quantidade = (float) $item['quantidade'];
                $valorUnitario = (float) $item['valor_unitario'];
                $valorItem = round($quantidade * $valorUnitario, 2);
                $valorProdutos += $valorItem;

                $variacaoId = $item['produto_variacao_id'] ?? null;
                if ($variacaoId) {
                    $variacao = $produto->variacoes()->findOrFail($variacaoId);
                    abort_if($variacao->produto_vinculado_id !== null, 422, "Esta variação de \"{$produto->nome}\" usa o estoque do produto vinculado - compre o produto vinculado diretamente.");
                }

                $compra->itens()->create([
                    'empresa_id' => $empresa->id,
                    'produto_id' => $produto->id,
                    'produto_variacao_id' => $variacaoId,
                    'quantidade' => $quantidade,
                    'valor_unitario' => $valorUnitario,
                    'valor_total' => $valorItem,
                ]);
            }

            $this->atualizarTotais($compra, $valorProdutos);

            return $compra->fresh('itens.produto');
        });
    }

    /**
     * Edita uma compra. Antes de confirmar, pode alterar qualquer campo, inclusive
     * frete/desconto (recalcula os totais). Depois de confirmada, também pode
     * alterar qualquer campo - o contas a pagar e o lançamento no plano de contas
     * vinculados (enquanto em aberto) são corrigidos junto -, mas só se o contas
     * a pagar ainda não tiver sido pago (senão teria que estornar o pagamento à
     * parte, igual cancelar()), já que trocar o fornecedor ou os valores de uma
     * dívida já paga reescreveria um registro financeiro encerrado.
     */
    public function atualizar(Compra $compra, array $dados): Compra
    {
        return DB::transaction(function () use ($compra, $dados) {
            abort_if($compra->status === 'cancelada', 422, 'Esta compra foi cancelada e não pode ser editada.');

            $confirmada = $compra->status === 'confirmada';
            $tocaFinanceiro = array_key_exists('valor_frete', $dados) || array_key_exists('valor_desconto', $dados)
                || array_key_exists('fornecedor_id', $dados);

            if ($confirmada && $tocaFinanceiro) {
                $this->garantirContaPagarEmAberto($compra);
            }

            if (array_key_exists('fornecedor_id', $dados)) {
                $fornecedor = Fornecedor::where('empresa_id', $compra->empresa_id)->findOrFail($dados['fornecedor_id']);
                $dados['fornecedor_id'] = $fornecedor->id;
            }

            $compra->update(array_intersect_key($dados, array_flip([
                'fornecedor_id', 'numero_nota', 'serie_nota', 'data_emissao', 'data_entrada', 'vencimento_conta_pagar',
                'valor_frete', 'valor_desconto',
            ])));

            if (array_key_exists('valor_frete', $dados) || array_key_exists('valor_desconto', $dados)) {
                $this->atualizarTotais($compra, (float) $compra->itens()->sum('valor_total'));
            }

            if ($confirmada) {
                $this->sincronizarContaPagar($compra->fresh());
            }

            // O lançamento no plano de contas usa o vencimento, não a emissão/entrada
            // da nota (ver LancamentoCompraService) - corrigir o vencimento precisa
            // mover o lançamento junto, senão ele fica com a data antiga.
            $this->lancamentoCompraService->registrar($compra);

            return $compra->fresh('itens.produto');
        });
    }

    /**
     * Corrige quantidade/valor de um item lançado errado. Numa compra pendente,
     * só atualiza o item e os totais da nota. Numa compra confirmada, também
     * ajusta a diferença no estoque (e no custo do produto) e sincroniza o
     * contas a pagar/lançamento vinculados - bloqueado se o contas a pagar já
     * foi pago.
     */
    public function atualizarItem(ItemCompra $item, array $dados): ItemCompra
    {
        return DB::transaction(function () use ($item, $dados) {
            $compra = $item->compra;
            abort_if($compra->status === 'cancelada', 422, 'Esta compra foi cancelada e não pode ser editada.');

            $confirmada = $compra->status === 'confirmada';

            if ($confirmada) {
                $this->garantirContaPagarEmAberto($compra);
            }

            $quantidadeAntiga = (float) $item->quantidade;
            $quantidade = array_key_exists('quantidade', $dados) ? (float) $dados['quantidade'] : $quantidadeAntiga;
            $valorUnitario = array_key_exists('valor_unitario', $dados) ? (float) $dados['valor_unitario'] : (float) $item->valor_unitario;

            $item->update([
                'quantidade' => $quantidade,
                'valor_unitario' => $valorUnitario,
                'valor_total' => round($quantidade * $valorUnitario, 2),
            ]);

            if ($confirmada && $item->produto_id) {
                $delta = $quantidade - $quantidadeAntiga;
                $produto = Produto::lockForUpdate()->findOrFail($item->produto_id);

                if ($delta !== 0.0) {
                    if ($item->produto_variacao_id) {
                        // Mesma regra da confirmação: a diferença soma/subtrai na variação E no produto pai.
                        ProdutoVariacao::lockForUpdate()->find($item->produto_variacao_id)?->increment('estoque_atual', $delta);
                    }

                    $produto->increment('estoque_atual', $delta);
                }

                $produto->update(['preco_custo' => $valorUnitario]);
            }

            $this->atualizarTotais($compra, (float) $compra->itens()->sum('valor_total'));

            if ($confirmada) {
                $this->sincronizarContaPagar($compra->fresh());
            }

            return $item->fresh();
        });
    }

    /** Bloqueia edição de valores quando o contas a pagar vinculado já foi pago (teria que estornar o pagamento à parte). */
    private function garantirContaPagarEmAberto(Compra $compra): void
    {
        $contasPagarVinculadas = ContaPagar::where('compra_id', $compra->id)->get();
        abort_if(
            $contasPagarVinculadas->contains(fn (ContaPagar $c) => $c->status !== 'em_aberto'),
            422,
            'Esta compra tem um contas a pagar já pago e não pode ter os valores alterados.'
        );
    }

    /** Refaz o contas a pagar e o lançamento no plano de contas (idempotente) com os valores atuais da compra. */
    private function sincronizarContaPagar(Compra $compra): void
    {
        ContaPagar::where('compra_id', $compra->id)
            ->where('status', 'em_aberto')
            ->update([
                'fornecedor_id' => $compra->fornecedor_id,
                'valor' => $compra->valor_total,
                'vencimento' => $compra->vencimento_conta_pagar ?? $compra->data_entrada,
            ]);

        $this->lancamentoCompraService->registrar($compra);
    }

    /**
     * Remove um item lançado errado. Numa compra pendente, só atualiza os
     * totais da nota. Numa compra confirmada, estorna o estoque já lançado
     * para o produto (e variação) do item e sincroniza o contas a pagar/
     * lançamento vinculados - bloqueado se o contas a pagar já foi pago.
     */
    public function excluirItem(ItemCompra $item): Compra
    {
        return DB::transaction(function () use ($item) {
            $compra = $item->compra;
            abort_if($compra->status === 'cancelada', 422, 'Esta compra foi cancelada e não pode ser editada.');

            $confirmada = $compra->status === 'confirmada';
            if ($confirmada) {
                $this->garantirContaPagarEmAberto($compra);
            }

            if ($confirmada && $item->produto_id) {
                if ($item->produto_variacao_id) {
                    ProdutoVariacao::lockForUpdate()->find($item->produto_variacao_id)?->decrement('estoque_atual', $item->quantidade);
                }
                Produto::lockForUpdate()->find($item->produto_id)?->decrement('estoque_atual', $item->quantidade);
            }

            $item->delete();

            $this->atualizarTotais($compra, (float) $compra->itens()->sum('valor_total'));

            if ($confirmada) {
                $this->sincronizarContaPagar($compra->fresh());
            }

            return $compra->fresh('itens.produto');
        });
    }

    /** Corrige quantidade/valor de um item lançado errado - só enquanto a compra está pendente. */
    public function atualizarItem(ItemCompra $item, array $dados): ItemCompra
    {
        $compra = $item->compra;
        abort_if($compra->status !== 'pendente', 422, 'Só é possível editar itens de uma nota pendente.');

        $quantidade = array_key_exists('quantidade', $dados) ? (float) $dados['quantidade'] : (float) $item->quantidade;
        $valorUnitario = array_key_exists('valor_unitario', $dados) ? (float) $dados['valor_unitario'] : (float) $item->valor_unitario;

        $item->update([
            'quantidade' => $quantidade,
            'valor_unitario' => $valorUnitario,
            'valor_total' => round($quantidade * $valorUnitario, 2),
        ]);

        $this->atualizarTotais($compra, (float) $compra->itens()->sum('valor_total'));

        return $item->fresh();
    }

    public function importarXml(Empresa $empresa, string $xmlConteudo): Compra
    {
        $xml = @simplexml_load_string($xmlConteudo);

        if ($xml === false) {
            throw ValidationException::withMessages(['xml' => 'Arquivo XML inválido.']);
        }

        $nfe = $xml->NFe ?? $xml;
        $infNFe = $nfe->infNFe ?? null;

        if ($infNFe === null) {
            throw ValidationException::withMessages(['xml' => 'XML não é uma NFe válida.']);
        }

        $chaveAcesso = ltrim((string) ($infNFe['Id'] ?? ''), 'NFe');

        if ($chaveAcesso !== '' && Compra::where('chave_acesso', $chaveAcesso)->exists()) {
            throw ValidationException::withMessages(['xml' => 'Esta nota já foi importada anteriormente.']);
        }

        $emit = $infNFe->emit;
        $cnpjEmitente = preg_replace('/\D/', '', (string) $emit->CNPJ);

        $fornecedor = Fornecedor::where('empresa_id', $empresa->id)
            ->whereRaw("regexp_replace(cnpj, '\\D', '', 'g') = ?", [$cnpjEmitente])
            ->first();

        if (! $fornecedor) {
            throw ValidationException::withMessages([
                'fornecedor' => "Fornecedor com CNPJ {$cnpjEmitente} não cadastrado. Cadastre o fornecedor antes de importar a nota.",
            ]);
        }

        $ide = $infNFe->ide;
        $total = (float) $infNFe->total->ICMSTot->vNF;

        return DB::transaction(function () use ($empresa, $fornecedor, $infNFe, $ide, $chaveAcesso, $total, $xmlConteudo) {
            $compra = Compra::create([
                'empresa_id' => $empresa->id,
                'fornecedor_id' => $fornecedor->id,
                'numero_nota' => (string) $ide->nNF,
                'serie_nota' => (string) $ide->serie,
                'chave_acesso' => $chaveAcesso !== '' ? $chaveAcesso : null,
                'tipo_entrada' => 'xml',
                'data_emissao' => $this->parseDataNfe((string) $ide->dhEmi),
                'data_entrada' => now()->toDateString(),
                'valor_total' => $total,
                'status' => 'pendente',
                'xml_conteudo' => $xmlConteudo,
            ]);

            $valorProdutos = 0;

            foreach ($infNFe->det as $det) {
                $prod = $det->prod;
                $ean = (string) $prod->cEAN;
                $quantidade = (float) $prod->qCom;
                $valorUnitario = (float) $prod->vUnCom;
                $valorItem = (float) $prod->vProd;
                $valorProdutos += $valorItem;

                $produto = null;
                if ($ean !== '' && $ean !== 'SEM GTIN') {
                    $produto = Produto::where('empresa_id', $empresa->id)
                        ->where('codigo_barras', $ean)
                        ->first();
                }

                $compra->itens()->create([
                    'empresa_id' => $empresa->id,
                    'produto_id' => $produto?->id,
                    'codigo_produto_fornecedor' => (string) $prod->cProd,
                    'descricao_xml' => (string) $prod->xProd,
                    'quantidade' => $quantidade,
                    'valor_unitario' => $valorUnitario,
                    'valor_total' => $valorItem,
                    'ncm' => (string) $prod->NCM,
                    'cfop' => (string) $prod->CFOP,
                ]);
            }

            $compra->update(['valor_produtos' => $valorProdutos]);

            return $compra->fresh('itens.produto');
        });
    }

    /**
     * Vincula (ou troca) o produto de um item - inclusive de um item que já
     * estava vinculado a outro produto. Numa compra confirmada: se o item
     * nunca teve produto (primeira vinculação - caso de item de XML sem
     * correspondência automática), soma a quantidade no produto agora
     * vinculado, já que esse estoque nunca tinha sido lançado; se já tinha
     * um produto (troca), estorna do antigo e soma no novo. Em ambos os
     * casos atualiza o custo do produto com o valor unitário do item, e é
     * bloqueado se o contas a pagar vinculado já foi pago.
     */
    public function vincularItem(ItemCompra $item, ?int $produtoId, ?array $dadosNovoProduto): ItemCompra
    {
        return DB::transaction(function () use ($item, $produtoId, $dadosNovoProduto) {
            $compra = $item->compra;
            abort_if($compra->status === 'cancelada', 422, 'Esta compra foi cancelada e não pode ser editada.');

            $confirmada = $compra->status === 'confirmada';
            if ($confirmada) {
                $this->garantirContaPagarEmAberto($compra);
            }

            if ($produtoId) {
                $produto = Produto::where('empresa_id', $item->empresa_id)->findOrFail($produtoId);
            } elseif ($dadosNovoProduto) {
                $produto = Produto::create([
                    'empresa_id' => $item->empresa_id,
                    'fornecedor_id' => $item->compra->fornecedor_id,
                    'nome' => $dadosNovoProduto['nome'] ?? $item->descricao_xml,
                    'tipo' => 'fisico',
                    'codigo_barras' => $dadosNovoProduto['codigo_barras'] ?? null,
                    'unidade' => $dadosNovoProduto['unidade'] ?? 'UN',
                    'ncm' => $item->ncm,
                    'preco_custo' => $item->valor_unitario,
                    'preco_venda' => $dadosNovoProduto['preco_venda'] ?? $item->valor_unitario,
                    'estoque_atual' => 0,
                    'ativo' => true,
                ]);
            } else {
                throw ValidationException::withMessages(['produto' => 'Informe um produto existente ou os dados para cadastrar um novo.']);
            }

            $produtoAntigoId = $item->produto_id;

            if ($confirmada && $produtoAntigoId !== $produto->id) {
                if ($produtoAntigoId) {
                    // Troca de produto: estorna o estoque já lançado no antigo.
                    if ($item->produto_variacao_id) {
                        ProdutoVariacao::lockForUpdate()->find($item->produto_variacao_id)?->decrement('estoque_atual', $item->quantidade);
                    }
                    Produto::lockForUpdate()->find($produtoAntigoId)?->decrement('estoque_atual', $item->quantidade);
                }

                // Primeira vinculação ou produto novo: soma a quantidade que ainda não tinha sido lançada.
                if ($item->produto_variacao_id) {
                    ProdutoVariacao::lockForUpdate()->find($item->produto_variacao_id)?->increment('estoque_atual', $item->quantidade);
                }
                Produto::lockForUpdate()->findOrFail($produto->id)->increment('estoque_atual', $item->quantidade);
                $produto->update(['preco_custo' => $item->valor_unitario]);
            }

            $item->update(['produto_id' => $produto->id]);

            return $item->fresh('produto');
        });
    }

    public function confirmar(Compra $compra, int $usuarioId): Compra
    {
        return DB::transaction(function () use ($compra) {
            $compra->loadMissing('itens');

            if ($compra->status !== 'pendente') {
                throw ValidationException::withMessages(['status' => 'Esta compra já foi confirmada ou cancelada.']);
            }

            foreach ($compra->itens as $item) {
                if (! $item->produto_id) {
                    throw ValidationException::withMessages(['itens' => "O item \"{$item->descricao_xml}\" ainda não está vinculado a um produto."]);
                }
            }

            foreach ($compra->itens as $item) {
                $produto = Produto::lockForUpdate()->findOrFail($item->produto_id);
                $quantidade = $item->quantidade;

                if ($item->produto_variacao_id) {
                    // Mesma regra da venda (ProdutoVariacao::baixar, na direção inversa):
                    // entrada soma na variação E no produto pai, numa única baixa - nunca só num dos dois lados.
                    $variacao = ProdutoVariacao::lockForUpdate()->findOrFail($item->produto_variacao_id);
                    $variacao->increment('estoque_atual', $quantidade);
                }

                $produto->increment('estoque_atual', $quantidade);
                $produto->update(['preco_custo' => $item->valor_unitario]);
            }

            $compra->update(['status' => 'confirmada']);

            ContaPagar::create([
                'empresa_id' => $compra->empresa_id,
                'fornecedor_id' => $compra->fornecedor_id,
                'compra_id' => $compra->id,
                'historico' => "Compra #{$compra->id}" . ($compra->numero_nota ? " - NF {$compra->numero_nota}" : ''),
                'valor' => $compra->valor_total,
                // Entrada manual pode informar o vencimento combinado com o fornecedor;
                // XML não tem como (importação sem intervenção do usuário), cai no padrão antigo.
                'vencimento' => $compra->vencimento_conta_pagar ?? $compra->data_entrada,
                'status' => 'em_aberto',
            ]);

            $this->lancamentoCompraService->registrar($compra);

            return $compra->fresh(['itens.produto', 'fornecedor']);
        });
    }

    public function cancelar(Compra $compra): Compra
    {
        return DB::transaction(function () use ($compra) {
            if ($compra->status === 'cancelada') {
                throw ValidationException::withMessages(['status' => 'Esta compra já está cancelada.']);
            }

            if ($compra->status === 'confirmada') {
                $compra->loadMissing('itens.produto');
                foreach ($compra->itens as $item) {
                    if ($item->produto_variacao_id) {
                        ProdutoVariacao::lockForUpdate()->find($item->produto_variacao_id)?->decrement('estoque_atual', $item->quantidade);
                    }

                    $item->produto?->decrement('estoque_atual', $item->quantidade);
                }
            }

            // Contas a pagar gerada na confirmação: se já foi paga, não cancela
            // automaticamente (teria que estornar o pagamento à parte, igual venda/carteira).
            $contasPagarVinculadas = ContaPagar::where('compra_id', $compra->id)->get();
            if ($contasPagarVinculadas->contains(fn (ContaPagar $c) => $c->status !== 'em_aberto')) {
                throw ValidationException::withMessages(['status' => 'Esta compra tem um contas a pagar já pago e não pode ser cancelada automaticamente.']);
            }
            ContaPagar::where('compra_id', $compra->id)->where('status', 'em_aberto')->delete();

            $compra->update(['status' => 'cancelada']);

            $this->lancamentoCompraService->estornar($compra);

            return $compra->fresh('itens.produto');
        });
    }

    private function atualizarTotais(Compra $compra, float $valorProdutos): void
    {
        $valorTotal = $valorProdutos + (float) $compra->valor_frete - (float) $compra->valor_desconto;

        $compra->update([
            'valor_produtos' => $valorProdutos,
            'valor_total' => $valorTotal,
        ]);
    }

    private function parseDataNfe(string $dhEmi): ?string
    {
        if ($dhEmi === '') {
            return null;
        }

        return substr($dhEmi, 0, 10);
    }
}
