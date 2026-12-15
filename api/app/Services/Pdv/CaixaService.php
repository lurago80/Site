<?php

namespace App\Services\Pdv;

use App\Models\Caixa;
use App\Models\Empresa;
use App\Models\GravaBanco;
use App\Models\LancamentoPlanoConta;
use App\Models\PlanoContas;
use App\Models\TransferenciaPlanoContas;
use App\Models\Venda;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Controle de caixa físico do PDV (Escopo v2, decisão de 2026-07-21):
 * abertura, fechamento, sangria e suprimento são todos lançados como
 * linhas em `caixas`. O caixa está "aberto" quando existe uma linha
 * tipo=abertura sem uma linha tipo=fechamento posterior - um único
 * caixa por empresa por vez (não por operador/terminal, mesmo escopo
 * simples já usado pelo resto do PDV).
 */
class CaixaService
{
    public function statusAtual(int $empresaId): array
    {
        $aberturaAtual = $this->aberturaEmAberto($empresaId);

        if ($aberturaAtual === null) {
            return ['status' => 'fechado', 'saldo' => null, 'abertura' => null];
        }

        $movimentosDesdeAbertura = Caixa::where('empresa_id', $empresaId)
            ->where('id', '>=', $aberturaAtual->id)
            ->whereIn('tipo', ['abertura', 'sangria', 'suprimento', 'venda'])
            ->get();

        $saldo = $movimentosDesdeAbertura->sum(
            fn (Caixa $m) => $m->tipo === 'sangria' ? -$m->valor : $m->valor
        );

        return ['status' => 'aberto', 'saldo' => $saldo, 'abertura' => $aberturaAtual];
    }

    public function abrir(Empresa $empresa, int $usuarioId, float $valor, ?string $observacao): Caixa
    {
        if ($this->aberturaEmAberto($empresa->id) !== null) {
            throw new \RuntimeException('Já existe um caixa aberto para esta empresa.');
        }

        return DB::transaction(function () use ($empresa, $usuarioId, $valor, $observacao) {
            $abertura = Caixa::create([
                'empresa_id' => $empresa->id,
                'usuario_id' => $usuarioId,
                'tipo' => 'abertura',
                'valor' => $valor,
                'data_hora' => now(),
                'observacao' => $observacao,
            ]);

            // O dinheiro que volta pra gaveta na abertura sai do Fundo de Caixa Diário
            // (003.005) - controla, no plano de contas, o dinheiro físico que "fica
            // solto no sistema" indo e vindo da gaveta todo dia.
            $this->transferirCaixaFisico(
                $empresa->id, $usuarioId, $valor, '003.005', '003.006',
                "Abertura de caixa #{$abertura->id} - retirada do Fundo de Caixa Diário"
            );

            return $abertura;
        });
    }

    public function fechar(Empresa $empresa, int $usuarioId, float $valor, ?string $observacao): Caixa
    {
        if ($this->aberturaEmAberto($empresa->id) === null) {
            throw new \RuntimeException('Não há caixa aberto para fechar.');
        }

        return DB::transaction(function () use ($empresa, $usuarioId, $valor, $observacao) {
            $fechamento = Caixa::create([
                'empresa_id' => $empresa->id,
                'usuario_id' => $usuarioId,
                'tipo' => 'fechamento',
                'valor' => $valor,
                'data_hora' => now(),
                'observacao' => $observacao,
            ]);

            // O dinheiro contado no fechamento sai da gaveta (controle 003.006) e vai
            // pro Fundo de Caixa Diário (003.005), guardado até a próxima abertura.
            $this->transferirCaixaFisico(
                $empresa->id, $usuarioId, $valor, '003.006', '003.005',
                "Fechamento de caixa #{$fechamento->id} - recolhimento para o Fundo de Caixa Diário"
            );

            return $fechamento;
        });
    }

    /**
     * Lança a transferência automática entre as contas de controle do dinheiro
     * físico do caixa (Fundo de Caixa Diário / Caixa Físico Controle), na
     * abertura e no fechamento - mesmo mecanismo da Transferência entre Contas
     * manual, só que disparado automaticamente. Se a empresa não tiver as duas
     * contas cadastradas (códigos 003.005 e 003.006), não lança nada - esse
     * controle é opcional, a abertura/fechamento do caixa continua normal.
     */
    private function transferirCaixaFisico(int $empresaId, int $usuarioId, float $valor, string $codigoOrigem, string $codigoDestino, string $historico): void
    {
        if ($valor <= 0) {
            return;
        }

        $contaOrigem = PlanoContas::where('empresa_id', $empresaId)->where('codigo', $codigoOrigem)->first();
        $contaDestino = PlanoContas::where('empresa_id', $empresaId)->where('codigo', $codigoDestino)->first();

        if ($contaOrigem === null || $contaDestino === null) {
            return;
        }

        $data = now('America/Sao_Paulo')->toDateString();

        $transferencia = TransferenciaPlanoContas::create([
            'empresa_id' => $empresaId,
            'usuario_id' => $usuarioId,
            'plano_conta_origem_id' => $contaOrigem->id,
            'plano_conta_destino_id' => $contaDestino->id,
            'valor' => $valor,
            'data' => $data,
            'historico' => $historico,
        ]);

        $base = [
            'empresa_id' => $empresaId,
            'transferencia_id' => $transferencia->id,
            'origem' => 'transferencia',
            'data' => $data,
        ];

        LancamentoPlanoConta::create($base + [
            'plano_conta_id' => $contaOrigem->id,
            'valor' => -$valor,
            'historico' => "Transferência para {$contaDestino->codigo} - {$contaDestino->nome}: {$historico}",
        ]);

        LancamentoPlanoConta::create($base + [
            'plano_conta_id' => $contaDestino->id,
            'valor' => $valor,
            'historico' => "Transferência de {$contaOrigem->codigo} - {$contaOrigem->nome}: {$historico}",
        ]);
    }

    public function registrarMovimento(Empresa $empresa, int $usuarioId, string $tipo, float $valor, ?string $observacao): Caixa
    {
        if ($this->aberturaEmAberto($empresa->id) === null) {
            throw new \RuntimeException('Não há caixa aberto - abra o caixa antes de lançar sangria/suprimento.');
        }

        return Caixa::create([
            'empresa_id' => $empresa->id,
            'usuario_id' => $usuarioId,
            'tipo' => $tipo,
            'valor' => $valor,
            'data_hora' => now(),
            'observacao' => $observacao,
        ]);
    }

    /**
     * Lança a entrada de uma venda paga em dinheiro no caixa físico
     * aberto no momento. Se não houver caixa aberto (empresa vendendo
     * fora do fluxo normal do PDV), não lança nada - não há gaveta para
     * receber o valor, e travar a venda por isso seria pior que só não
     * refletir no caixa.
     */
    public function registrarVenda(Empresa $empresa, int $usuarioId, float $valor, ?string $observacao): ?Caixa
    {
        if ($this->aberturaEmAberto($empresa->id) === null) {
            return null;
        }

        return Caixa::create([
            'empresa_id' => $empresa->id,
            'usuario_id' => $usuarioId,
            'tipo' => 'venda',
            'valor' => $valor,
            'data_hora' => now(),
            'observacao' => $observacao,
        ]);
    }

    /**
     * Desfaz no caixa a entrada em dinheiro de uma venda cancelada: lança uma
     * linha tipo=venda com valor negativo (o saldo soma as linhas de venda).
     * Devolve null quando a venda nunca entrou no caixa (não havia caixa
     * aberto na hora). O dinheiro só pode sair da gaveta do turno em que
     * entrou - vender num turno e cancelar noutro quebraria o fechamento
     * daquele turno, então isso é recusado.
     */
    public function estornarVenda(Empresa $empresa, int $usuarioId, Venda $venda): ?Caixa
    {
        $entrada = Caixa::where('empresa_id', $empresa->id)
            ->where('tipo', 'venda')
            ->where('observacao', "Venda #{$venda->id}")
            ->first();

        if ($entrada === null) {
            return null;
        }

        $abertura = $this->aberturaEmAberto($empresa->id);

        if ($abertura === null) {
            throw new \RuntimeException('Esta venda foi paga em dinheiro: abra o caixa para estornar o valor antes de cancelar.');
        }

        if ($entrada->id < $abertura->id) {
            throw new \RuntimeException('Esta venda em dinheiro é de um turno de caixa já fechado e não pode ser cancelada aqui.');
        }

        return Caixa::create([
            'empresa_id' => $empresa->id,
            'usuario_id' => $usuarioId,
            'tipo' => 'venda',
            'valor' => -abs((float) $entrada->valor),
            'data_hora' => now(),
            'observacao' => "Estorno da venda #{$venda->id} (cancelada)",
        ]);
    }

    /**
     * Resumo de um turno de caixa (da abertura até o fechamento, ou até
     * agora se ainda aberto): vendas do PDV por forma de pagamento (espécie),
     * suprimentos, sangrias e o saldo esperado em dinheiro na gaveta.
     * Sem $aberturaId, usa o turno mais recente.
     *
     * @return array<string, mixed>|null null quando a empresa nunca abriu o caixa
     */
    public function resumoTurno(int $empresaId, ?int $aberturaId = null): ?array
    {
        $abertura = Caixa::with('usuario:id,name')
            ->where('empresa_id', $empresaId)
            ->where('tipo', 'abertura')
            ->when($aberturaId, fn ($q) => $q->where('id', $aberturaId))
            ->latest('id')
            ->first();

        if ($abertura === null) {
            return null;
        }

        $fechamento = Caixa::with('usuario:id,name')
            ->where('empresa_id', $empresaId)
            ->where('tipo', 'fechamento')
            ->where('id', '>', $abertura->id)
            ->orderBy('id')
            ->first();

        $fim = $fechamento?->data_hora ?? now();

        $movimentos = Caixa::with('usuario:id,name')
            ->where('empresa_id', $empresaId)
            ->where('id', '>', $abertura->id)
            ->when($fechamento, fn ($q) => $q->where('id', '<', $fechamento->id))
            ->whereIn('tipo', ['suprimento', 'sangria'])
            ->orderBy('id')
            ->get();

        $vendas = Venda::with(['formaPagamento', 'pagamentos.formaPagamento', 'pagamentos.bandeiraCartao'])
            ->where('empresa_id', $empresaId)
            ->where('canal', 'pdv')
            ->where('status_pagamento', 'pago')
            ->whereBetween('data_venda', [$abertura->data_hora, $fim])
            ->get();

        $porEspecie = $this->agruparPorEspecie($vendas);

        $vendasDinheiro = (float) $porEspecie->where('dinheiro', true)->sum('valor');
        $suprimentos = (float) $movimentos->where('tipo', 'suprimento')->sum('valor');
        $sangrias = (float) $movimentos->where('tipo', 'sangria')->sum('valor');
        $esperado = (float) $abertura->valor + $vendasDinheiro + $suprimentos - $sangrias;

        return [
            'abertura' => $abertura,
            'fechamento' => $fechamento,
            'fim' => $fim,
            'movimentos' => $movimentos,
            'por_especie' => $porEspecie,
            'total_vendas' => round((float) $porEspecie->where('informativa', false)->sum('valor'), 2),
            'qtd_vendas' => (int) $porEspecie->where('informativa', false)->sum('quantidade'),
            'vendas_dinheiro' => $vendasDinheiro,
            'suprimentos' => $suprimentos,
            'sangrias' => $sangrias,
            'saldo_esperado' => round($esperado, 2),
            'diferenca' => $fechamento ? round((float) $fechamento->valor - $esperado, 2) : null,
        ];
    }

    /**
     * Recebimentos de carteira (contas a receber pagas) do dia informado, agrupados por
     * espécie (forma de pagamento usada na hora do recebimento) - no mesmo formato de
     * `por_especie` do resumoTurno, pra poder ser somado/mesclado com ele no relatório.
     * É por dia calendário (data_movimento do lançamento bancário), não por turno: o
     * cliente pode pagar a carteira num horário em que o caixa do PDV nem está aberto.
     */
    public function recebimentosCarteiraDoDia(int $empresaId, string $data): Collection
    {
        return GravaBanco::with('formaPagamento')
            ->where('empresa_id', $empresaId)
            ->where('origem', 'conta_receber')
            ->whereDate('data_movimento', $data)
            ->get()
            ->groupBy(fn (GravaBanco $g) => $g->formaPagamento?->descricao ?? 'Não informada')
            ->map(fn ($grupo, $descricao) => [
                'descricao' => $descricao,
                'dinheiro' => $grupo->first()->formaPagamento?->tipo === 'dinheiro',
                'informativa' => false,
                'quantidade' => $grupo->count(),
                'valor' => round((float) $grupo->sum('valor'), 2),
            ])
            ->sortByDesc('valor')
            ->values();
    }

    /**
     * Vendas pagas num período (por data calendário, fuso America/Sao_Paulo),
     * agrupadas por espécie (forma de pagamento) - mesmo formato de
     * `resumoTurno`, mas por dia/intervalo, não por turno de caixa: cobre o
     * dia inteiro mesmo que o caixa físico tenha sido aberto/fechado mais de
     * uma vez, ou nem tenha sido usado (ex.: só vendas da loja virtual).
     */
    public function vendasPorEspecieNoPeriodo(int $empresaId, string $dataInicio, string $dataFim, ?string $canal = null): array
    {
        $fuso = 'America/Sao_Paulo';
        $inicio = \Illuminate\Support\Carbon::parse($dataInicio, $fuso)->startOfDay()->utc();
        $fim = \Illuminate\Support\Carbon::parse($dataFim, $fuso)->endOfDay()->utc();

        $vendas = Venda::with(['formaPagamento', 'pagamentos.formaPagamento', 'pagamentos.bandeiraCartao'])
            ->where('empresa_id', $empresaId)
            ->where('status_pagamento', 'pago')
            ->whereBetween('data_venda', [$inicio, $fim])
            ->when($canal, fn ($q, $c) => $q->where('canal', $c))
            ->get();

        $porEspecie = $this->agruparPorEspecie($vendas);

        return [
            'por_especie' => $porEspecie,
            'total_vendas' => round((float) $porEspecie->where('informativa', false)->sum('valor'), 2),
            'qtd_vendas' => (int) $porEspecie->where('informativa', false)->sum('quantidade'),
            'vendas_dinheiro' => (float) $porEspecie->where('dinheiro', true)->sum('valor'),
        ];
    }

    /**
     * Agrupa vendas (com `formaPagamento` e `pagamentos.formaPagamento` já
     * carregados) por espécie - cortesia e consumo interno à parte (bucket
     * informativo), pagamento misto fatiado por forma, usado tanto pelo
     * resumo de turno de caixa quanto pelo relatório de vendas por espécie.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function agruparPorEspecie(Collection $vendas): Collection
    {
        // Cortesia e consumo interno zeram o valor da venda (sem pagamento nenhum) -
        // continuam num bucket informativo à parte, por descrição.
        $semReceita = $vendas->filter(fn (Venda $v) => $v->cortesia || $v->ehConsumoInterno());

        // Pagamento misto: cada forma usada numa venda vira uma linha em
        // `venda_pagamentos` - uma venda dividida (ex.: metade dinheiro, metade
        // cartão) aparece fatiada nos grupos certos, em vez de inteira num só.
        // Vendas antigas (de antes desse recurso existir) não têm linha nenhuma
        // aqui - caem no fallback abaixo, usando a forma única de sempre.
        $comPagamento = $vendas->reject(fn (Venda $v) => $v->cortesia || $v->ehConsumoInterno() || $v->pagamentos->isEmpty());
        $semPagamentoRegistrado = $vendas->reject(fn (Venda $v) => $v->cortesia || $v->ehConsumoInterno() || $v->pagamentos->isNotEmpty());

        // Monta uma "linha" por ocorrência (pagamento ou venda) com descrição/tipo/valor
        // normalizados, pra depois somar tudo junto por descrição - um merge direto de
        // mapas já agregados substituiria em vez de somar quando a mesma espécie
        // aparece em mais de uma origem (ex.: dinheiro em venda antiga + venda nova).
        $linhas = $comPagamento
            ->flatMap(fn (Venda $v) => $v->pagamentos)
            ->map(fn ($p) => [
                'descricao' => $p->formaPagamento?->descricao ?? 'Não informada',
                'dinheiro' => $p->formaPagamento?->tipo === 'dinheiro',
                'informativa' => false,
                'valor' => (float) $p->valor,
            ])
            ->concat($semPagamentoRegistrado->map(fn (Venda $v) => [
                'descricao' => $v->formaPagamento?->descricao ?? 'Não informada',
                'dinheiro' => $v->formaPagamento?->tipo === 'dinheiro',
                'informativa' => false,
                'valor' => (float) $v->valor_total,
            ]))
            ->concat($semReceita->map(fn (Venda $v) => [
                'descricao' => $v->cortesia ? 'Cortesia' : ($v->formaPagamento?->descricao ?? 'Consumo interno'),
                'dinheiro' => false,
                'informativa' => true,
                'valor' => (float) $v->valor_total,
            ]));

        return $linhas
            ->groupBy('descricao')
            ->map(fn ($grupo, $descricao) => [
                'descricao' => $descricao,
                'dinheiro' => $grupo->first()['dinheiro'],
                'informativa' => $grupo->first()['informativa'],
                'quantidade' => $grupo->count(),
                'valor' => round($grupo->sum('valor'), 2),
            ])
            ->sortByDesc('valor')
            ->values();
    }

    private function aberturaEmAberto(int $empresaId): ?Caixa
    {
        $ultimaAbertura = Caixa::where('empresa_id', $empresaId)
            ->where('tipo', 'abertura')
            ->latest('id')
            ->first();

        if ($ultimaAbertura === null) {
            return null;
        }

        $temFechamentoPosterior = Caixa::where('empresa_id', $empresaId)
            ->where('tipo', 'fechamento')
            ->where('id', '>', $ultimaAbertura->id)
            ->exists();

        return $temFechamentoPosterior ? null : $ultimaAbertura;
    }
}
