<?php

namespace App\Services;

use App\Enums\EstadoFactura;
use App\Enums\TipoMovimiento;
use App\Exceptions\StockInsuficienteException;
use App\Models\Factura;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reglas de negocio de las ventas: emitir y anular facturas.
 *
 * Todo ocurre en una transacción que bloquea las filas de los productos (SELECT ... FOR UPDATE)
 * en orden de id. Si veinte vendedores venden a la vez la última unidad, el primero que obtiene
 * el bloqueo descuenta el stock y los demás esperan, leen stock 0 y reciben 409.
 */
class VentaService
{
    /**
     * Prefijo de establecimiento y punto de emisión del número de factura (001-001-000000123).
     */
    private const PREFIJO_NUMERO = '001-001-';

    /**
     * Nombre del contador de facturas en la tabla secuenciales.
     */
    private const SECUENCIAL = 'facturas';

    public function __construct(private InventarioService $inventario) {}

    /**
     * Emite la factura de una venta, descuenta el stock y registra los movimientos de inventario.
     *
     * Los precios e IVA se toman del producto guardado, nunca del cliente.
     *
     * @param  array{cliente_id: int, forma_pago: string, observacion?: string|null, items: list<array{producto_id: int, cantidad: int, descuento?: numeric|null}>}  $datos
     *
     * @throws StockInsuficienteException Si algún producto no tiene stock suficiente (409).
     * @throws ValidationException Si un producto ya no está disponible o un descuento supera el importe de su línea (422).
     */
    public function registrar(User $vendedor, array $datos): Factura
    {
        return DB::transaction(function () use ($vendedor, $datos): Factura {
            $productos = $this->bloquearProductos(array_column($datos['items'], 'producto_id'));

            $this->verificarDisponibilidad($datos['items'], $productos);

            $lineas = $this->calcularLineas($datos['items'], $productos);

            $factura = Factura::create([
                'cliente_id' => $datos['cliente_id'],
                'user_id' => $vendedor->id,
                'numero' => $this->siguienteNumero(),
                'fecha_emision' => now(),
                'forma_pago' => $datos['forma_pago'],
                'estado' => EstadoFactura::Emitida,
                'observacion' => $datos['observacion'] ?? null,
                ...$this->calcularTotales($lineas),
            ]);

            foreach ($lineas as $linea) {
                $factura->detalles()->create($linea['detalle']);

                $this->inventario->mover(
                    $linea['producto'],
                    TipoMovimiento::Venta,
                    -$linea['detalle']['cantidad'],
                    $vendedor,
                    factura: $factura,
                );
            }

            return $factura->load(['cliente', 'vendedor', 'detalles']);
        }, attempts: 3);
    }

    /**
     * Anula una factura emitida sin borrarla y devuelve sus unidades al inventario.
     *
     * Bloquea primero los productos y después la factura, en el mismo orden que registrar(),
     * para no provocar interbloqueos con una venta simultánea.
     */
    public function anular(Factura $factura, User $usuario, string $motivo): Factura
    {
        return DB::transaction(function () use ($factura, $usuario, $motivo): Factura {
            $detalles = $factura->detalles()->get();

            $productos = Producto::withTrashed()
                ->whereKey($detalles->pluck('producto_id')->unique())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $facturaBloqueada = Factura::query()->whereKey($factura->id)->lockForUpdate()->firstOrFail();

            abort_if(
                $facturaBloqueada->estado === EstadoFactura::Anulada,
                Response::HTTP_CONFLICT,
                'La factura ya está anulada.',
            );

            foreach ($detalles as $detalle) {
                $this->inventario->mover(
                    $productos[$detalle->producto_id],
                    TipoMovimiento::Anulacion,
                    $detalle->cantidad,
                    $usuario,
                    "Anulación de la factura {$facturaBloqueada->numero}: {$motivo}",
                    $facturaBloqueada,
                );
            }

            $facturaBloqueada->update([
                'estado' => EstadoFactura::Anulada,
                'observacion' => trim(($facturaBloqueada->observacion ?? '')."\nAnulada: {$motivo}"),
            ]);

            return $facturaBloqueada->load(['cliente', 'vendedor', 'detalles']);
        }, attempts: 3);
    }

    /**
     * Bloquea las filas de los productos en orden de id para que dos ventas no se bloqueen en cruz.
     *
     * @param  list<int>  $ids
     * @return Collection<int, Producto>
     */
    private function bloquearProductos(array $ids): Collection
    {
        return Producto::query()
            ->whereKey($ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    /**
     * Comprueba, ya con los productos bloqueados, que sigan activos y que alcance el stock de todos.
     *
     * @param  list<array{producto_id: int, cantidad: int}>  $items
     * @param  Collection<int, Producto>  $productos
     *
     * @throws ValidationException
     * @throws StockInsuficienteException
     */
    private function verificarDisponibilidad(array $items, Collection $productos): void
    {
        $faltantes = [];

        foreach ($items as $indice => $item) {
            $producto = $productos->get($item['producto_id']);

            if ($producto === null || ! $producto->activo) {
                throw ValidationException::withMessages([
                    "items.{$indice}.producto_id" => 'El producto seleccionado no está disponible.',
                ]);
            }

            if ($producto->stock < $item['cantidad']) {
                $faltantes[] = [
                    'producto_id' => $producto->id,
                    'codigo' => $producto->codigo,
                    'nombre' => $producto->nombre,
                    'stock_disponible' => $producto->stock,
                    'cantidad_solicitada' => $item['cantidad'],
                ];
            }
        }

        if ($faltantes !== []) {
            throw new StockInsuficienteException($faltantes);
        }
    }

    /**
     * Calcula los importes de cada línea en centavos para evitar errores de redondeo.
     *
     * @param  list<array{producto_id: int, cantidad: int, descuento?: numeric|null}>  $items
     * @param  Collection<int, Producto>  $productos
     * @return list<array{producto: Producto, centavos: array{subtotal: int, iva: int, descuento: int}, porcentaje_iva: float, detalle: array<string, mixed>}>
     *
     * @throws ValidationException Si el descuento supera el importe de la línea.
     */
    private function calcularLineas(array $items, Collection $productos): array
    {
        $lineas = [];

        foreach ($items as $indice => $item) {
            $producto = $productos[$item['producto_id']];
            $cantidad = (int) $item['cantidad'];
            $precio = $this->aCentavos($producto->precio);
            $descuento = $this->aCentavos($item['descuento'] ?? 0);
            $bruto = $cantidad * $precio;

            if ($descuento > $bruto) {
                throw ValidationException::withMessages([
                    "items.{$indice}.descuento" => 'El descuento no puede superar el importe de la línea.',
                ]);
            }

            $porcentajeIva = (float) $producto->porcentaje_iva;
            $subtotal = $bruto - $descuento;
            $iva = (int) round($subtotal * $porcentajeIva / 100);

            $lineas[] = [
                'producto' => $producto,
                'centavos' => ['subtotal' => $subtotal, 'iva' => $iva, 'descuento' => $descuento],
                'porcentaje_iva' => $porcentajeIva,
                'detalle' => [
                    'producto_id' => $producto->id,
                    'codigo_producto' => $producto->codigo,
                    'descripcion' => $producto->nombre,
                    'cantidad' => $cantidad,
                    'precio_unitario' => $precio / 100,
                    'descuento' => $descuento / 100,
                    'subtotal' => $subtotal / 100,
                    'porcentaje_iva' => $porcentajeIva,
                    'valor_iva' => $iva / 100,
                    'total' => ($subtotal + $iva) / 100,
                ],
            ];
        }

        return $lineas;
    }

    /**
     * Totales del encabezado: subtotales por tarifa de IVA, descuento, IVA y total.
     *
     * @param  list<array{centavos: array{subtotal: int, iva: int, descuento: int}, porcentaje_iva: float}>  $lineas
     * @return array{subtotal_iva_0: float, subtotal_iva_15: float, descuento: float, iva: float, total: float}
     */
    private function calcularTotales(array $lineas): array
    {
        $subtotalIva0 = 0;
        $subtotalIva15 = 0;
        $descuento = 0;
        $iva = 0;

        foreach ($lineas as $linea) {
            if ($linea['porcentaje_iva'] > 0) {
                $subtotalIva15 += $linea['centavos']['subtotal'];
            } else {
                $subtotalIva0 += $linea['centavos']['subtotal'];
            }

            $descuento += $linea['centavos']['descuento'];
            $iva += $linea['centavos']['iva'];
        }

        return [
            'subtotal_iva_0' => $subtotalIva0 / 100,
            'subtotal_iva_15' => $subtotalIva15 / 100,
            'descuento' => $descuento / 100,
            'iva' => $iva / 100,
            'total' => ($subtotalIva0 + $subtotalIva15 + $iva) / 100,
        ];
    }

    /**
     * Siguiente número secuencial de factura.
     *
     * Bloquea solo la fila del contador de facturas (se toma después de los productos, igual en
     * todas las ventas) y la incrementa en la misma transacción: si la venta falla el número no
     * se consume. El índice único de facturas.numero es la última barrera.
     */
    private function siguienteNumero(): string
    {
        $contador = DB::table('secuenciales')
            ->where('nombre', self::SECUENCIAL)
            ->lockForUpdate()
            ->first(['id', 'valor']);

        $secuencial = $contador->valor + 1;

        DB::table('secuenciales')
            ->where('id', $contador->id)
            ->update(['valor' => $secuencial, 'updated_at' => now()]);

        return self::PREFIJO_NUMERO.sprintf('%09d', $secuencial);
    }

    /**
     * Convierte un importe decimal (string o número) a centavos.
     */
    private function aCentavos(string|int|float $importe): int
    {
        return (int) round((float) $importe * 100);
    }
}
