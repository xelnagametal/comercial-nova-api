<?php

namespace App\Models;

use App\Enums\EstadoFactura;
use App\Enums\FormaPago;
use App\Enums\Permiso;
use Database\Factories\FacturaFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'cliente_id',
    'user_id',
    'numero',
    'fecha_emision',
    'subtotal_iva_0',
    'subtotal_iva_15',
    'descuento',
    'iva',
    'total',
    'forma_pago',
    'estado',
    'observacion',
])]
class Factura extends Model
{
    /** @use HasFactory<FacturaFactory> */
    use HasFactory, SoftDeletes;

    /**
     * El cliente facturado, aunque se haya eliminado después (la factura conserva su historial).
     *
     * @return BelongsTo<Cliente, $this>
     */
    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class)->withTrashed();
    }

    /**
     * El usuario vendedor que emitió la factura, aunque se haya eliminado después.
     *
     * @return BelongsTo<User, $this>
     */
    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    /**
     * @return HasMany<DetalleFactura, $this>
     */
    public function detalles(): HasMany
    {
        return $this->hasMany(DetalleFactura::class);
    }

    /**
     * @return HasMany<MovimientoInventario, $this>
     */
    public function movimientosInventario(): HasMany
    {
        return $this->hasMany(MovimientoInventario::class);
    }

    /**
     * Facturas que el usuario puede consultar: todas si tiene `ventas.ver_todas`, si no solo las suyas.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visiblesPara(Builder $query, User $usuario): void
    {
        $query->when(
            ! $usuario->can(Permiso::VentasVerTodas->value),
            fn (Builder $query) => $query->whereBelongsTo($usuario, 'vendedor'),
        );
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha_emision' => 'datetime',
            'subtotal_iva_0' => 'decimal:2',
            'subtotal_iva_15' => 'decimal:2',
            'descuento' => 'decimal:2',
            'iva' => 'decimal:2',
            'total' => 'decimal:2',
            'forma_pago' => FormaPago::class,
            'estado' => EstadoFactura::class,
        ];
    }
}
