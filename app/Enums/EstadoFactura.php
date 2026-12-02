<?php

namespace App\Enums;

/**
 * Estados de una factura: se emite al registrar la venta y se anula sin borrarla.
 */
enum EstadoFactura: string
{
    case Emitida = 'emitida';
    case Anulada = 'anulada';
}
