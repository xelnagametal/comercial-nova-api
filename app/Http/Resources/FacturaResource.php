<?php

namespace App\Http\Resources;

use App\Models\Factura;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Factura emitida por una venta: encabezado, cliente, vendedor y, en el detalle, sus líneas.
 *
 * @mixin Factura
 */
class FacturaResource extends JsonResource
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
            'numero' => $this->numero,
            'fecha_emision' => $this->fecha_emision,
            'estado' => $this->estado,
            'forma_pago' => $this->forma_pago,
            'subtotal_iva_0' => $this->subtotal_iva_0,
            'subtotal_iva_15' => $this->subtotal_iva_15,
            'descuento' => $this->descuento,
            'iva' => $this->iva,
            'total' => $this->total,
            'observacion' => $this->observacion,
            'cliente' => new ClienteResource($this->whenLoaded('cliente')),
            'vendedor' => $this->whenLoaded('vendedor', fn () => [
                'id' => $this->vendedor->id,
                'name' => $this->vendedor->name,
            ]),
            'detalles' => DetalleFacturaResource::collection($this->whenLoaded('detalles')),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
