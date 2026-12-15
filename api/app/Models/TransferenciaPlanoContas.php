<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Transferência manual de valor entre duas contas do plano de contas (ver
 * DashboardController::transferenciaPlanoContasCriar). Gera dois lançamentos em
 * lancamentos_plano_contas (saída na origem, entrada no destino).
 */
#[Fillable(['empresa_id', 'usuario_id', 'plano_conta_origem_id', 'plano_conta_destino_id', 'valor', 'data', 'historico'])]
class TransferenciaPlanoContas extends Model
{
    protected $table = 'transferencias_plano_contas';

    protected function casts(): array
    {
        return [
            'valor' => 'decimal:2',
            'data' => 'date',
        ];
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function planoContaOrigem(): BelongsTo
    {
        return $this->belongsTo(PlanoContas::class, 'plano_conta_origem_id');
    }

    public function planoContaDestino(): BelongsTo
    {
        return $this->belongsTo(PlanoContas::class, 'plano_conta_destino_id');
    }

    public function lancamentos(): HasMany
    {
        return $this->hasMany(LancamentoPlanoConta::class, 'transferencia_id');
    }
}
