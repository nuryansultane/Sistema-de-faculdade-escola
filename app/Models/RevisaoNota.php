<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Pedido de revisão de uma nota de pauta publicada (RF-75, RN-09): pedida → deferida (nova nota) ou indeferida.
 * Guarda a nota anterior e a nova; a pauta continua a mostrar a nota em vigor. Só por App\Services\RevisaoService.
 *
 * @property int $id
 * @property int $pauta_linha_id
 * @property string $estado
 * @property string $motivo
 * @property int|null $pedida_por
 * @property string|null $nota_anterior
 * @property string|null $nota_final_anterior
 * @property string|null $nota_nova
 * @property string|null $nota_final_nova
 * @property string|null $decisao
 * @property int|null $decidida_por
 * @property Carbon|null $decidida_em
 * @property Carbon $created_at
 * @property-read PautaLinha $linha
 * @property-read User|null $pedidaPor
 * @property-read User|null $decididaPor
 */
class RevisaoNota extends Model
{
    public const PEDIDA = 'pedida';

    public const DEFERIDA = 'deferida';

    public const INDEFERIDA = 'indeferida';

    public const ESTADOS = [self::PEDIDA => 'Por decidir', self::DEFERIDA => 'Deferida', self::INDEFERIDA => 'Indeferida'];

    protected $table = 'revisoes_nota';

    protected $fillable = [
        'pauta_linha_id', 'estado', 'motivo', 'pedida_por', 'nota_anterior', 'nota_final_anterior', 'nota_nova', 'nota_final_nova',
        'decisao', 'decidida_por', 'decidida_em',
    ];

    protected function casts(): array
    {
        return [
            'nota_anterior' => 'decimal:2', 'nota_final_anterior' => 'decimal:2', 'nota_nova' => 'decimal:2', 'nota_final_nova' => 'decimal:2',
            'decidida_em' => 'datetime',
        ];
    }

    /** @return BelongsTo<PautaLinha, $this> */
    public function linha(): BelongsTo
    {
        return $this->belongsTo(PautaLinha::class, 'pauta_linha_id');
    }

    /** @return BelongsTo<User, $this> */
    public function pedidaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pedida_por');
    }

    /** @return BelongsTo<User, $this> */
    public function decididaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decidida_por');
    }
}
