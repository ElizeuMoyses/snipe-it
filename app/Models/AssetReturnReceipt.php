<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssetReturnReceipt extends Model
{
    public const MANUAL_REASONS = [
        'return' => 'Devolução do equipamento',
        'replacement' => 'Substituição',
        'transfer' => 'Transferência de responsabilidade',
        'termination' => 'Desligamento',
        'correction' => 'Correção cadastral',
        'other' => 'Outros',
    ];

    public const REASONS = self::MANUAL_REASONS + [
        'status' => 'Alteração de status',
        'deletion' => 'Exclusão do ativo',
        'declined' => 'Recusa do aceite',
        'import' => 'Atualização por importação',
        'bulk' => 'Desvinculação em lote',
        'unlink' => 'Desvinculação de ativo',
    ];

    protected $guarded = ['id'];

    protected $hidden = ['snapshot', 'verification_token', 'assignment_version'];

    protected $casts = [
        'effective_at' => 'datetime',
        'physically_received' => 'boolean',
        'snapshot' => 'array',
    ];
}
