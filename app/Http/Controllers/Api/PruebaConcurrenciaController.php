<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\PruebaConcurrenciaRequest;
use App\Models\Producto;
use App\Services\PruebaConcurrenciaService;
use Illuminate\Http\JsonResponse;

/**
 * Ejecuta en el servidor las pruebas de concurrencia de los dos problemas críticos del caso
 * (la venta sin stock y la edición simultánea) y devuelve el resultado para mostrarlo en el frontend.
 *
 * Las pruebas modifican datos reales: dejan el stock del producto en 0 y registran una factura,
 * o suben en uno la versión del producto.
 */
class PruebaConcurrenciaController extends Controller
{
    /**
     * Veinte vendedores (por defecto) intentan vender a la vez la última unidad de un producto.
     */
    public function ventaSimultanea(PruebaConcurrenciaRequest $request, PruebaConcurrenciaService $pruebas): JsonResponse
    {
        return response()->json(['data' => $pruebas->ventaSimultanea(
            $request->root().'/api',
            $request->user(),
            $this->producto($request),
            $request->integer('peticiones', 20),
        )]);
    }

    /**
     * Diez usuarios (por defecto) guardan a la vez el mismo producto con la misma versión.
     */
    public function edicionSimultanea(PruebaConcurrenciaRequest $request, PruebaConcurrenciaService $pruebas): JsonResponse
    {
        return response()->json(['data' => $pruebas->edicionSimultanea(
            $request->root().'/api',
            $request->user(),
            $this->producto($request),
            $request->integer('peticiones', 10),
        )]);
    }

    /**
     * Producto indicado en la petición, o null para usar el primero activo.
     */
    private function producto(PruebaConcurrenciaRequest $request): ?Producto
    {
        return $request->has('producto_id') ? Producto::findOrFail($request->integer('producto_id')) : null;
    }
}
