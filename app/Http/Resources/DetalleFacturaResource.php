<?php

namespace App\Http\Resources;

use App\Models\DetalleFactura;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Línea de una factura con la copia del código y la descripción del producto vendido.
 *
 * @mixin DetalleFactura
 */
class DetalleFacturaResource extends JsonResource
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
            'producto_id' => $this->producto_id,
            'codigo_producto' => $this->codigo_producto,
            'descripcion' => $this->descripcion,
            'cantidad' => $this->cantidad,
            'precio_unitario' => $this->precio_unitario,
            'descuento' => $this->descuento,
            'subtotal' => $this->subtotal,
            'porcentaje_iva' => $this->porcentaje_iva,
            'valor_iva' => $this->valor_iva,
            'total' => $this->total,
        ];
    }
}
