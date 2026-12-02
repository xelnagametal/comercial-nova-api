<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use RuntimeException;

/**
 * Una operación pidió más unidades de las que hay en stock.
 *
 * Se responde 409 (conflicto con el estado actual del inventario) con el detalle de cada
 * producto faltante, para que el cliente muestre el aviso y recargue el stock. Es una regla de
 * negocio esperada, no un fallo: no se registra en el log.
 */
class StockInsuficienteException extends RuntimeException implements ShouldntReport
{
    /**
     * @param  list<array{producto_id: int, codigo: string, nombre: string, stock_disponible: int, cantidad_solicitada: int}>  $faltantes
     */
    public function __construct(public readonly array $faltantes)
    {
        parent::__construct('Stock insuficiente. Otro usuario pudo haber vendido estas unidades; recargue el stock e intente de nuevo.');
    }

    /**
     * Respuesta JSON 409 con los productos sin stock suficiente.
     */
    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'productos' => $this->faltantes,
        ], Response::HTTP_CONFLICT);
    }
}
