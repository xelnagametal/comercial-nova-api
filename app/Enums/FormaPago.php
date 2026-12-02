<?php

namespace App\Enums;

/**
 * Formas de pago aceptadas al registrar una venta.
 */
enum FormaPago: string
{
    case Efectivo = 'efectivo';
    case Tarjeta = 'tarjeta';
    case Transferencia = 'transferencia';
}
