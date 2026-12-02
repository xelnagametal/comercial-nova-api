<?php

use App\Enums\Rol;
use App\Models\MovimientoInventario;
use App\Models\Producto;

beforeEach(function () {
    actingAsRol(Rol::Administrador);
});

it('lists the movements newest first and filters them by product', function () {
    $producto = Producto::factory()->create();
    $antiguo = MovimientoInventario::factory()->for($producto)->create(['created_at' => now()->subDay()]);
    $reciente = MovimientoInventario::factory()->for($producto)->ajuste()->create(['created_at' => now()]);
    MovimientoInventario::factory()->create();

    $response = $this->getJson("/api/movimientos-inventario?producto_id={$producto->id}");

    $response->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.id', $reciente->id)
        ->assertJsonPath('data.0.tipo', 'ajuste')
        ->assertJsonPath('data.0.producto.codigo', $producto->codigo)
        ->assertJsonPath('data.1.id', $antiguo->id);
});

it('registers a stock entry', function () {
    $administrador = actingAsRol(Rol::Administrador);
    $producto = Producto::factory()->sinStock()->create(['version' => 1]);

    $response = $this->postJson('/api/movimientos-inventario', [
        'producto_id' => $producto->id,
        'tipo' => 'entrada',
        'cantidad' => 12,
        'motivo' => 'Compra a proveedor',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.tipo', 'entrada')
        ->assertJsonPath('data.cantidad', 12)
        ->assertJsonPath('data.stock_resultante', 12)
        ->assertJsonPath('data.usuario.id', $administrador->id);
    expect($producto->refresh())->stock->toBe(12)->version->toBe(1);
});

it('registers a negative adjustment', function () {
    $producto = Producto::factory()->create(['stock' => 10]);

    $response = $this->postJson('/api/movimientos-inventario', [
        'producto_id' => $producto->id,
        'tipo' => 'ajuste',
        'cantidad' => -3,
        'motivo' => 'Merma por daño',
    ]);

    $response->assertCreated()->assertJsonPath('data.stock_resultante', 7);
    expect($producto->refresh()->stock)->toBe(7);
});

it('returns 409 when an adjustment would leave the stock below zero', function () {
    $producto = Producto::factory()->create(['stock' => 2]);

    $response = $this->postJson('/api/movimientos-inventario', [
        'producto_id' => $producto->id,
        'tipo' => 'ajuste',
        'cantidad' => -3,
        'motivo' => 'Conteo físico',
    ]);

    $response->assertConflict()->assertJsonPath('productos.0.stock_disponible', 2);
    expect($producto->refresh()->stock)->toBe(2);
    expect(MovimientoInventario::count())->toBe(0);
});

it('rejects invalid movements', function (array $overrides, string $field, string $message) {
    $producto = Producto::factory()->create();

    $response = $this->postJson('/api/movimientos-inventario', [
        'producto_id' => $producto->id,
        'tipo' => 'entrada',
        'cantidad' => 5,
        ...$overrides,
    ]);

    $response->assertUnprocessable()->assertJsonValidationErrors([$field => $message]);
})->with([
    'sale typed by hand' => [['tipo' => 'venta'], 'tipo', 'The selected tipo is invalid.'],
    'negative entry' => [['cantidad' => -5], 'cantidad', 'The cantidad field must be at least 1.'],
    'zero adjustment' => [['tipo' => 'ajuste', 'cantidad' => 0, 'motivo' => 'Conteo'], 'cantidad', 'The selected cantidad is invalid.'],
    'adjustment without reason' => [['tipo' => 'ajuste', 'cantidad' => 2], 'motivo', 'The motivo field is required.'],
]);

it('does not let a vendedor see or change the inventory', function () {
    actingAsRol(Rol::Vendedor);
    $producto = Producto::factory()->create(['stock' => 4]);

    $this->getJson('/api/movimientos-inventario')->assertForbidden();
    $this->postJson('/api/movimientos-inventario', [
        'producto_id' => $producto->id,
        'tipo' => 'entrada',
        'cantidad' => 5,
    ])->assertForbidden();

    expect($producto->refresh()->stock)->toBe(4);
});
