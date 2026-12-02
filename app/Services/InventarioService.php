<?php

namespace App\Services;

use App\Enums\TipoMovimiento;
use App\Exceptions\StockInsuficienteException;
use App\Models\Factura;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Único punto donde cambia el stock de los productos.
 *
 * Cada cambio se hace sobre la fila bloqueada del producto (SELECT ... FOR UPDATE) y deja un
 * movimiento de inventario con el stock resultante (kardex). El stock nunca queda negativo.
 *
 * No sube la `version` del producto: la edición del producto nunca escribe el stock, así que
 * vender o ajustar no debe hacer fallar con 409 a quien corrige un precio al mismo tiempo.
 */
class InventarioService
{
    /**
     * Registra una entrada o un ajuste manual en su propia transacción.
     *
     * @throws StockInsuficienteException Si un ajuste negativo deja el stock bajo cero.
     */
    public function registrarMovimientoManual(
        Producto $producto,
        TipoMovimiento $tipo,
        int $cantidad,
        ?string $motivo,
        User $usuario,
    ): MovimientoInventario {
        return DB::transaction(function () use ($producto, $tipo, $cantidad, $motivo, $usuario): MovimientoInventario {
            $productoBloqueado = Producto::query()->whereKey($producto->id)->lockForUpdate()->firstOrFail();

            return $this->mover($productoBloqueado, $tipo, $cantidad, $usuario, $motivo);
        }, attempts: 3);
    }

    /**
     * Cambia el stock de un producto ya bloqueado por la transacción en curso y registra el movimiento.
     *
     * @throws StockInsuficienteException Si el stock resultante sería negativo.
     */
    public function mover(
        Producto $productoBloqueado,
        TipoMovimiento $tipo,
        int $cantidad,
        User $usuario,
        ?string $motivo = null,
        ?Factura $factura = null,
    ): MovimientoInventario {
        $stockResultante = $productoBloqueado->stock + $cantidad;

        if ($stockResultante < 0) {
            throw new StockInsuficienteException([[
                'producto_id' => $productoBloqueado->id,
                'codigo' => $productoBloqueado->codigo,
                'nombre' => $productoBloqueado->nombre,
                'stock_disponible' => $productoBloqueado->stock,
                'cantidad_solicitada' => -$cantidad,
            ]]);
        }

        $productoBloqueado->stock = $stockResultante;
        $productoBloqueado->save();

        return MovimientoInventario::create([
            'producto_id' => $productoBloqueado->id,
            'user_id' => $usuario->id,
            'factura_id' => $factura?->id,
            'tipo' => $tipo,
            'cantidad' => $cantidad,
            'stock_resultante' => $stockResultante,
            'motivo' => $motivo,
        ]);
    }
}
