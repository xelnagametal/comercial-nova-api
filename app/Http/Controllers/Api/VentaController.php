<?php

namespace App\Http\Controllers\Api;

use App\Enums\EstadoFactura;
use App\Http\Controllers\Controller;
use App\Http\Requests\VentaRequest;
use App\Http\Resources\FacturaResource;
use App\Models\Factura;
use App\Services\VentaService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Ventas: cada venta registrada emite una factura (tablas facturas y detalle_facturas).
 *
 * Quien no tiene `ventas.ver_todas` solo ve las facturas que emitió.
 */
class VentaController extends Controller
{
    /**
     * Lista las facturas visibles para el usuario, de la más reciente a la más antigua, con filtros
     * opcionales y paginadas con ?per_page (máx. 100).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filtros = $request->validate([
            'numero' => ['sometimes', 'string', 'max:17'],
            'estado' => ['sometimes', Rule::enum(EstadoFactura::class)],
            'cliente_id' => ['sometimes', 'integer'],
            'user_id' => ['sometimes', 'integer'],
            'desde' => ['sometimes', 'date'],
            'hasta' => ['sometimes', 'date', 'after_or_equal:desde'],
        ]);

        $facturas = Factura::query()
            ->visiblesPara($request->user())
            ->with(['cliente', 'vendedor'])
            ->when($filtros['numero'] ?? null, fn (Builder $query, string $numero) => $query->where('numero', 'like', "%{$numero}%"))
            ->when($filtros['estado'] ?? null, fn (Builder $query, string $estado) => $query->where('estado', $estado))
            ->when($filtros['cliente_id'] ?? null, fn (Builder $query, int|string $clienteId) => $query->where('cliente_id', $clienteId))
            ->when($filtros['user_id'] ?? null, fn (Builder $query, int|string $userId) => $query->where('user_id', $userId))
            ->when($filtros['desde'] ?? null, fn (Builder $query, string $desde) => $query->whereDate('fecha_emision', '>=', $desde))
            ->when($filtros['hasta'] ?? null, fn (Builder $query, string $hasta) => $query->whereDate('fecha_emision', '<=', $hasta))
            ->orderByDesc('fecha_emision')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return FacturaResource::collection($facturas);
    }

    /**
     * Registra una venta: emite la factura y descuenta el stock en una sola transacción (201).
     * Si algún producto no tiene stock suficiente responde 409 y no guarda nada.
     */
    public function store(VentaRequest $request, VentaService $ventas): FacturaResource
    {
        return new FacturaResource($ventas->registrar($request->user(), $request->validated()));
    }

    /**
     * Muestra una factura con su cliente, vendedor y líneas. Responde 404 si no es visible para el usuario.
     */
    public function show(Request $request, Factura $factura): FacturaResource
    {
        abort_unless(
            Factura::query()->visiblesPara($request->user())->whereKey($factura->id)->exists(),
            Response::HTTP_NOT_FOUND,
        );

        return new FacturaResource($factura->load(['cliente', 'vendedor', 'detalles']));
    }

    /**
     * Anula una factura emitida sin borrarla y devuelve sus unidades al inventario.
     * Responde 409 si ya estaba anulada.
     */
    public function anular(Request $request, Factura $factura, VentaService $ventas): FacturaResource
    {
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'max:255'],
        ]);

        return new FacturaResource($ventas->anular($factura, $request->user(), $datos['motivo']));
    }
}
