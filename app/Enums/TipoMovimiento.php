<?php

namespace App\Enums;

/**
 * Tipos de movimiento de inventario. La cantidad del movimiento lleva signo.
 */
enum TipoMovimiento: string
{
    /** Ingreso de mercadería (cantidad positiva). */
    case Entrada = 'entrada';

    /** Corrección manual por conteo físico, merma, etc. (cantidad con signo). */
    case Ajuste = 'ajuste';

    /** Salida por una venta facturada (cantidad negativa). */
    case Venta = 'venta';

    /** Devolución al inventario por anular una factura (cantidad positiva). */
    case Anulacion = 'anulacion';

    /**
     * Tipos que se registran manualmente desde el endpoint de inventario.
     *
     * @return list<self>
     */
    public static function manuales(): array
    {
        return [self::Entrada, self::Ajuste];
    }
}
