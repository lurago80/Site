<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['empresa_id', 'descricao', 'taxa_credito', 'taxa_debito', 'taxa_pix', 'ativo'])]
class BandeiraCartao extends Model
{
    protected $table = 'bandeiras_cartao';

    protected function casts(): array
    {
        return [
            'taxa_credito' => 'decimal:2',
            'taxa_debito' => 'decimal:2',
            'taxa_pix' => 'decimal:2',
            'ativo' => 'boolean',
        ];
    }

    /** Taxa aplicável conforme o tipo da forma de pagamento usada na venda. */
    public function taxaPara(string $tipoFormaPagamento): float
    {
        return match ($tipoFormaPagamento) {
            'cartao_credito' => (float) $this->taxa_credito,
            'cartao_debito' => (float) $this->taxa_debito,
            'pix' => (float) $this->taxa_pix,
            default => 0.0,
        };
    }
}
