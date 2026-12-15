<?php

namespace App\Services\Dashboard;

use App\Models\Produto;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Relatório de produtos (código, descrição, quantidade em estoque, custo e
 * venda, com totais por produto) exportado em .xlsx para conferência externa.
 */
class PlanilhaProdutosEstoque
{
    private const ABA = 'Produtos';

    private const CABECALHOS = [
        'Código', 'Descrição', 'Quantidade', 'Preço de custo', 'Total de custo', 'Preço de venda', 'Total de venda',
    ];

    public function exportar(int $empresaId): string
    {
        $produtos = Produto::where('empresa_id', $empresaId)->orderBy('nome')->get();

        $planilha = new Spreadsheet;
        $aba = $planilha->getActiveSheet()->setTitle(self::ABA);
        $aba->fromArray(self::CABECALHOS, null, 'A1');

        $totalCusto = 0.0;
        $totalVenda = 0.0;

        foreach ($produtos as $i => $produto) {
            $linha = $i + 2;
            $quantidade = (float) $produto->estoque_atual;
            $precoCusto = (float) $produto->preco_custo;
            $precoVenda = (float) $produto->preco_venda;
            $custoTotal = round($quantidade * $precoCusto, 2);
            $vendaTotal = round($quantidade * $precoVenda, 2);

            $aba->fromArray([
                $produto->codigo,
                $produto->nome,
                $quantidade,
                $precoCusto,
                $custoTotal,
                $precoVenda,
                $vendaTotal,
            ], null, "A{$linha}");

            $totalCusto += $custoTotal;
            $totalVenda += $vendaTotal;
        }

        $ultimaLinha = $produtos->count() + 1;
        $aba->getStyle("A1:G1")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1F4E78']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $aba->getStyle("D2:G{$ultimaLinha}")->getNumberFormat()->setFormatCode('#,##0.00');
        $aba->getStyle("C2:C{$ultimaLinha}")->getNumberFormat()->setFormatCode('#,##0.###');

        if ($produtos->isNotEmpty()) {
            $linhaTotal = $ultimaLinha + 1;
            $aba->setCellValue("B{$linhaTotal}", 'Totais');
            $aba->setCellValue("E{$linhaTotal}", round($totalCusto, 2));
            $aba->setCellValue("G{$linhaTotal}", round($totalVenda, 2));
            $aba->getStyle("A{$linhaTotal}:G{$linhaTotal}")->getFont()->setBold(true);
            $aba->getStyle("E{$linhaTotal}:G{$linhaTotal}")->getNumberFormat()->setFormatCode('#,##0.00');
        }

        for ($c = 1; $c <= count(self::CABECALHOS); $c++) {
            $aba->getColumnDimensionByColumn($c)->setAutoSize(true);
        }
        $aba->freezePane('A2');
        $aba->setAutoFilter('A1:'.Coordinate::stringFromColumnIndex(count(self::CABECALHOS)).$ultimaLinha);

        $nomeArquivo = "exportacoes/relatorio-produtos-{$empresaId}-".now()->format('YmdHis').'.xlsx';
        Storage::makeDirectory(dirname($nomeArquivo));
        $caminho = Storage::path($nomeArquivo);
        (IOFactory::createWriter($planilha, 'Xlsx'))->save($caminho);

        return $caminho;
    }
}
