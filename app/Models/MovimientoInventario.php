<?php

namespace App\Models;

use App\Enums\TipoMovimiento;
use Database\Factories\MovimientoInventarioFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Table('movimientos_inventario')]
#[Fillable(['producto_id', 'user_id', 'factura_id', 'tipo', 'cantidad', 'stock_resultante', 'motivo'])]
class MovimientoInventario extends Model
{
    /** @use HasFactory<MovimientoInventarioFactory> */
    use HasFactory, SoftDeletes;

    /**
     * La tabla solo registra la fecha de creación.
     */
    public const UPDATED_AT = null;

    /**
     * El producto movido, aunque se haya eliminado después (el kardex conserva su historial).
     *
     * @return BelongsTo<Producto, $this>
     */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class)->withTrashed();
    }

    /**
     * El usuario que registró el movimiento, aunque se haya eliminado después.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /**
     * La factura que originó el movimiento (venta o anulación), aunque se haya eliminado después.
     *
     * @return BelongsTo<Factura, $this>
     */
    public function factura(): BelongsTo
    {
        return $this->belongsTo(Factura::class)->withTrashed();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tipo' => TipoMovimiento::class,
            'cantidad' => 'integer',
            'stock_resultante' => 'integer',
        ];
    }
}
