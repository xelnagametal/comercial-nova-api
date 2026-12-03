<?php

use App\Enums\Rol;
use App\Models\Cliente;
use App\Models\DetalleFactura;
use App\Models\Factura;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Payload válido para registrar una venta al cliente indicado, con los cambios indicados.
 *
 * @param  list<array<string, mixed>>  $items
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function ventaPayload(Cliente $cliente, array $items, array $overrides = []): array
{
    return [
        'cliente_id' => $cliente->id,
        'forma_pago' => 'efectivo',
        'items' => $items,
        ...$overrides,
    ];
}

/**
 * Factura emitida por el vendedor indicado con una línea del producto indicado.
 */
function facturaDe(User $vendedor, Producto $producto, int $cantidad = 2): Factura
{
    $factura = Factura::factory()->for($vendedor, 'vendedor')->create();
    DetalleFactura::factory()->for($factura)->for($producto)->create(['cantidad' => $cantidad]);

    return $factura;
}

beforeEach(function () {
    actingAsRol(Rol::Administrador);
});

it('registers a sale, computes the totals from stored prices and discounts the stock without bumping the version', function () {
    $vendedor = actingAsRol(Rol::Vendedor);
    $cliente = Cliente::factory()->create();
    $laptop = Producto::factory()->create(['precio' => 10.00, 'porcentaje_iva' => 15, 'stock' => 5, 'version' => 1]);
    $pan = Producto::factory()->sinIva()->create(['precio' => 2.50, 'stock' => 3]);

    $response = $this->postJson('/api/ventas', ventaPayload($cliente, [
        ['producto_id' => $laptop->id, 'cantidad' => 2, 'descuento' => 1.00, 'precio_unitario' => 0.01],
        ['producto_id' => $pan->id, 'cantidad' => 1],
    ], ['forma_pago' => 'tarjeta']));

    $response->assertCreated()
        ->assertJsonPath('data.numero', '001-001-000000001')
        ->assertJsonPath('data.estado', 'emitida')
        ->assertJsonPath('data.forma_pago', 'tarjeta')
        ->assertJsonPath('data.subtotal_iva_0', '2.50')
        ->assertJsonPath('data.subtotal_iva_15', '19.00')
        ->assertJsonPath('data.descuento', '1.00')
        ->assertJsonPath('data.iva', '2.85')
        ->assertJsonPath('data.total', '24.35')
        ->assertJsonPath('data.cliente.id', $cliente->id)
        ->assertJsonPath('data.vendedor.id', $vendedor->id)
        ->assertJsonPath('data.detalles.0.codigo_producto', $laptop->codigo)
        ->assertJsonPath('data.detalles.0.precio_unitario', '10.00')
        ->assertJsonPath('data.detalles.0.subtotal', '19.00')
        ->assertJsonPath('data.detalles.0.valor_iva', '2.85')
        ->assertJsonPath('data.detalles.0.total', '21.85');

    expect($laptop->refresh())->stock->toBe(3)->version->toBe(1);
    expect($pan->refresh()->stock)->toBe(2);
    $this->assertDatabaseHas('movimientos_inventario', [
        'producto_id' => $laptop->id,
        'user_id' => $vendedor->id,
        'factura_id' => $response->json('data.id'),
        'tipo' => 'venta',
        'cantidad' => -2,
        'stock_resultante' => 3,
    ]);
});

it('continues the invoice numbering from the counter', function () {
    DB::table('secuenciales')->where('nombre', 'facturas')->update(['valor' => 41]);
    $producto = Producto::factory()->create(['stock' => 5]);

    $response = $this->postJson('/api/ventas', ventaPayload(Cliente::factory()->create(), [
        ['producto_id' => $producto->id, 'cantidad' => 1],
    ]));

    $response->assertCreated()->assertJsonPath('data.numero', '001-001-000000042');
});

it('returns 409 and saves nothing when a product has not enough stock', function () {
    $conStock = Producto::factory()->create(['stock' => 10]);
    $ultimaUnidad = Producto::factory()->create(['stock' => 1]);

    $response = $this->postJson('/api/ventas', ventaPayload(Cliente::factory()->create(), [
        ['producto_id' => $conStock->id, 'cantidad' => 2],
        ['producto_id' => $ultimaUnidad->id, 'cantidad' => 2],
    ]));

    $response->assertConflict()
        ->assertJsonPath('message', 'Stock insuficiente. Otro usuario pudo haber vendido estas unidades; recargue el stock e intente de nuevo.')
        ->assertJsonCount(1, 'productos')
        ->assertJsonPath('productos.0.producto_id', $ultimaUnidad->id)
        ->assertJsonPath('productos.0.stock_disponible', 1)
        ->assertJsonPath('productos.0.cantidad_solicitada', 2);
    expect($conStock->refresh()->stock)->toBe(10);
    expect($ultimaUnidad->refresh()->stock)->toBe(1);
    expect(Factura::count())->toBe(0);
    expect(MovimientoInventario::count())->toBe(0);
    $this->assertDatabaseHas('secuenciales', ['nombre' => 'facturas', 'valor' => 0]);
});

it('rejects invalid sale data', function (Closure $payload, string $field, string $message) {
    $response = $this->postJson('/api/ventas', $payload());

    $response->assertUnprocessable()->assertJsonValidationErrors([$field => $message]);
    expect(Factura::count())->toBe(0);
})->with([
    'missing client' => [
        fn () => ['forma_pago' => 'efectivo', 'items' => [['producto_id' => Producto::factory()->create()->id, 'cantidad' => 1]]],
        'cliente_id',
        'The cliente id field is required.',
    ],
    'inactive client' => [
        fn () => ventaPayload(Cliente::factory()->inactivo()->create(), [['producto_id' => Producto::factory()->create()->id, 'cantidad' => 1]]),
        'cliente_id',
        'The selected cliente id is invalid.',
    ],
    'unknown payment method' => [
        fn () => ventaPayload(Cliente::factory()->create(), [['producto_id' => Producto::factory()->create()->id, 'cantidad' => 1]], ['forma_pago' => 'cheque']),
        'forma_pago',
        'The selected forma pago is invalid.',
    ],
    'no items' => [
        fn () => ventaPayload(Cliente::factory()->create(), []),
        'items',
        'The items field is required.',
    ],
    'inactive product' => [
        fn () => ventaPayload(Cliente::factory()->create(), [['producto_id' => Producto::factory()->inactivo()->create()->id, 'cantidad' => 1]]),
        'items.0.producto_id',
        'The selected items.0.producto_id is invalid.',
    ],
    'deleted product' => [
        fn () => ventaPayload(Cliente::factory()->create(), [['producto_id' => tap(Producto::factory()->create())->delete()->id, 'cantidad' => 1]]),
        'items.0.producto_id',
        'The selected items.0.producto_id is invalid.',
    ],
    'repeated product' => [
        fn () => ventaPayload(Cliente::factory()->create(), [
            ['producto_id' => $id = Producto::factory()->create()->id, 'cantidad' => 1],
            ['producto_id' => $id, 'cantidad' => 1],
        ]),
        'items.0.producto_id',
        'The items.0.producto_id field has a duplicate value.',
    ],
    'zero quantity' => [
        fn () => ventaPayload(Cliente::factory()->create(), [['producto_id' => Producto::factory()->create()->id, 'cantidad' => 0]]),
        'items.0.cantidad',
        'The items.0.cantidad field must be at least 1.',
    ],
    'discount greater than the line amount' => [
        fn () => ventaPayload(Cliente::factory()->create(), [
            ['producto_id' => Producto::factory()->create(['precio' => 5, 'stock' => 10])->id, 'cantidad' => 2, 'descuento' => 10.01],
        ]),
        'items.0.descuento',
        'El descuento no puede superar el importe de la línea.',
    ],
]);

it('lists only their own invoices to a vendedor, newest first', function () {
    $vendedor = actingAsRol(Rol::Vendedor);
    $antigua = Factura::factory()->for($vendedor, 'vendedor')->create(['fecha_emision' => now()->subDay()]);
    $reciente = Factura::factory()->for($vendedor, 'vendedor')->create(['fecha_emision' => now()]);
    Factura::factory()->create();

    $response = $this->getJson('/api/ventas');

    $response->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.id', $reciente->id)
        ->assertJsonPath('data.1.id', $antigua->id);
});

it('lists every invoice to an administrador and filters them', function () {
    Factura::factory()->count(2)->create();
    $anulada = Factura::factory()->anulada()->create();

    $this->getJson('/api/ventas')->assertOk()->assertJsonPath('meta.total', 3);
    $this->getJson('/api/ventas?estado=anulada')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $anulada->id);
});

it('filters invoices by the Ecuador date of a sale made at night', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 21:00', 'America/Guayaquil'));
    $producto = Producto::factory()->create(['stock' => 5]);

    $venta = $this->postJson('/api/ventas', ventaPayload(Cliente::factory()->create(), [
        ['producto_id' => $producto->id, 'cantidad' => 1],
    ]))->assertCreated();

    $this->getJson('/api/ventas?desde=2026-12-02&hasta=2026-12-02')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $venta->json('data.id'));
});

it('shows an invoice with its lines to its vendedor', function () {
    $vendedor = actingAsRol(Rol::Vendedor);
    $factura = facturaDe($vendedor, Producto::factory()->create());

    $response = $this->getJson("/api/ventas/{$factura->id}");

    $response->assertOk()
        ->assertJsonPath('data.numero', $factura->numero)
        ->assertJsonCount(1, 'data.detalles');
});

it('hides the invoices of other sellers from a vendedor', function () {
    actingAsRol(Rol::Vendedor);
    $ajena = Factura::factory()->create();

    $this->getJson("/api/ventas/{$ajena->id}")->assertNotFound();
});

it('voids an invoice and returns its units to the stock', function () {
    $administrador = actingAsRol(Rol::Administrador);
    $producto = Producto::factory()->create(['stock' => 5]);
    $factura = facturaDe(User::factory()->create(), $producto, cantidad: 2);

    $response = $this->postJson("/api/ventas/{$factura->id}/anular", ['motivo' => 'Cliente devolvió la compra']);

    $response->assertOk()->assertJsonPath('data.estado', 'anulada');
    expect($producto->refresh()->stock)->toBe(7);
    $this->assertDatabaseHas('facturas', ['id' => $factura->id, 'estado' => 'anulada', 'deleted_at' => null]);
    $this->assertDatabaseHas('movimientos_inventario', [
        'producto_id' => $producto->id,
        'user_id' => $administrador->id,
        'factura_id' => $factura->id,
        'tipo' => 'anulacion',
        'cantidad' => 2,
        'stock_resultante' => 7,
    ]);
});

it('returns 409 when voiding an invoice that is already void', function () {
    $producto = Producto::factory()->create(['stock' => 5]);
    $factura = facturaDe(User::factory()->create(), $producto);
    $factura->update(['estado' => 'anulada']);

    $response = $this->postJson("/api/ventas/{$factura->id}/anular", ['motivo' => 'Otra vez']);

    $response->assertConflict()->assertJsonPath('message', 'La factura ya está anulada.');
    expect($producto->refresh()->stock)->toBe(5);
});

it('requires a reason to void an invoice', function () {
    $factura = Factura::factory()->create();

    $this->postJson("/api/ventas/{$factura->id}/anular")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['motivo' => 'The motivo field is required.']);
});

it('does not let a vendedor void invoices', function () {
    $vendedor = actingAsRol(Rol::Vendedor);
    $factura = facturaDe($vendedor, Producto::factory()->create());

    $this->postJson("/api/ventas/{$factura->id}/anular", ['motivo' => 'Error'])->assertForbidden();

    expect($factura->refresh()->estado->value)->toBe('emitida');
});

it('returns 401 without a token', function (string $method, string $uri) {
    $this->app['auth']->forgetGuards();

    $this->json($method, $uri)->assertUnauthorized();
})->with([
    'GET /api/ventas' => ['GET', '/api/ventas'],
    'POST /api/ventas' => ['POST', '/api/ventas'],
    'GET /api/ventas/1' => ['GET', '/api/ventas/1'],
    'POST /api/ventas/1/anular' => ['POST', '/api/ventas/1/anular'],
]);
