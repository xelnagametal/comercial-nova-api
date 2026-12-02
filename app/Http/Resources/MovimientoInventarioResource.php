<?php

namespace App\Http\Resources;

use App\Models\MovimientoInventario;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Movimiento del kardex: cantidad con signo y stock que quedó después del movimiento.
 *
 * @mixin MovimientoInventario
 */
class MovimientoInventarioResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tipo' => $this->tipo,
            'cantidad' => $this->cantidad,
            'stock_resultante' => $this->stock_resultante,
            'motivo' => $this->motivo,
            'producto' => $this->whenLoaded('producto', fn () => [
                'id' => $this->producto->id,
                'codigo' => $this->producto->codigo,
                'nombre' => $this->producto->nombre,
            ]),
            'usuario' => $this->whenLoaded('user', fn () => [
                'id' => $this->user->id,
                'name' => $this->user->name,
            ]),
            'factura' => $this->whenLoaded('factura', fn () => $this->factura === null ? null : [
                'id' => $this->factura->id,
                'numero' => $this->factura->numero,
            ]),
            'created_at' => $this->created_at,
        ];
    }
}
