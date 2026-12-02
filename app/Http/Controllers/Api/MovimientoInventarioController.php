<?php

namespace App\Http\Controllers\Api;

use App\Enums\TipoMovimiento;
use App\Http\Controllers\Controller;
use App\Http\Requests\MovimientoInventarioRequest;
use App\Http\Resources\MovimientoInventarioResource;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Services\InventarioService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Kardex: historial de movimientos de stock y registro de entradas y ajustes manuales.
 */
class MovimientoInventarioController extends Controller
{
    /**
     * Lista los movimientos del más reciente al más antiguo, con filtros opcionales
     * y paginados con ?per_page (máx. 100).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filtros = $request->validate([
            'producto_id' => ['sometimes', 'integer'],
            'tipo' => ['sometimes', Rule::enum(TipoMovimiento::class)],
            'desde' => ['sometimes', 'date'],
            'hasta' => ['sometimes', 'date', 'after_or_equal:desde'],
        ]);

        $movimientos = MovimientoInventario::query()
            ->with(['producto', 'user', 'factura'])
            ->when($filtros['producto_id'] ?? null, fn (Builder $query, int|string $productoId) => $query->where('producto_id', $productoId))
            ->when($filtros['tipo'] ?? null, fn (Builder $query, string $tipo) => $query->where('tipo', $tipo))
            ->when($filtros['desde'] ?? null, fn (Builder $query, string $desde) => $query->whereDate('created_at', '>=', $desde))
            ->when($filtros['hasta'] ?? null, fn (Builder $query, string $hasta) => $query->whereDate('created_at', '<=', $hasta))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return MovimientoInventarioResource::collection($movimientos);
    }

    /**
     * Registra una entrada o un ajuste y actualiza el stock del producto (201).
     * Si un ajuste negativo deja el stock bajo cero responde 409.
     */
    public function store(MovimientoInventarioRequest $request, InventarioService $inventario): MovimientoInventarioResource
    {
        $movimiento = $inventario->registrarMovimientoManual(
            Producto::findOrFail($request->integer('producto_id')),
            $request->enum('tipo', TipoMovimiento::class),
            $request->integer('cantidad'),
            $request->validated('motivo'),
            $request->user(),
        );

        return new MovimientoInventarioResource($movimiento->load(['producto', 'user', 'factura']));
    }
}
