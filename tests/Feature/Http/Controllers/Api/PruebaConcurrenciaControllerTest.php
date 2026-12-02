<?php

use App\Enums\Rol;
use App\Models\Cliente;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Las pruebas llaman a la propia API por HTTP. Aquí se simula la API: la primera petición se
 * acepta y aplica su efecto en la base, como lo haría el servidor; las demás responden 409.
 *
 * @param  callable(): void  $efectoDeLaAceptada
 */
function simularApi(string $ruta, int $statusAceptada, array $cuerpoAceptada, callable $efectoDeLaAceptada): void
{
    $atendidas = 0;

    Http::preventStrayRequests();
    Http::fake([$ruta => function () use (&$atendidas, $statusAceptada, $cuerpoAceptada, $efectoDeLaAceptada) {
        if ($atendidas++ === 0) {
            $efectoDeLaAceptada();

            return Http::response($cuerpoAceptada, $statusAceptada);
        }

        return Http::response(['message' => 'Conflicto'], 409);
    }]);
}

beforeEach(function () {
    $this->administrador = actingAsRol(Rol::Administrador);
});

it('sends simultaneous sales of the last unit from the active sellers and reports a single accepted one', function () {
    $producto = Producto::factory()->create(['stock' => 5]);
    $cliente = Cliente::factory()->create();
    $vendedores = collect([usuarioConRol(Rol::Vendedor), usuarioConRol(Rol::Vendedor), usuarioConRol(Rol::Vendedor)]);
    usuarioConRol(Rol::Vendedor)->update(['activo' => false]);
    simularApi('*/api/ventas', 201, ['data' => ['numero' => '001-001-000000001']], fn () => $producto->update(['stock' => 0]));

    $response = $this->postJson('/api/pruebas/venta-simultanea', ['peticiones' => 6]);

    $response->assertOk()
        ->assertJsonPath('data.producto.id', $producto->id)
        ->assertJsonPath('data.peticiones', 6)
        ->assertJsonPath('data.stock_inicial', 1)
        ->assertJsonPath('data.stock_final', 0)
        ->assertJsonPath('data.aceptadas', 1)
        ->assertJsonPath('data.rechazadas', 5)
        ->assertJsonPath('data.errores', 0)
        ->assertJsonPath('data.correcta', true)
        ->assertJsonPath('data.facturas', ['001-001-000000001'])
        ->assertJsonPath('data.resultados.0.status', 201)
        ->assertJsonPath('data.resultados.0.factura', '001-001-000000001')
        ->assertJsonPath('data.resultados.1.status', 409)
        ->assertJsonPath('data.resultados.1.mensaje', 'Conflicto')
        ->assertJsonPath('data.resultados.3.usuario.id', $vendedores[0]->id);

    $ventas = Http::recorded()->map(fn (array $par): Request => $par[0]);
    expect($ventas)->toHaveCount(6)
        ->and($ventas->every(fn (Request $venta): bool => $venta->method() === 'POST' && $venta->data() === [
            'cliente_id' => $cliente->id,
            'forma_pago' => 'efectivo',
            'items' => [['producto_id' => $producto->id, 'cantidad' => 1]],
        ]))->toBeTrue()
        ->and($ventas->map(fn (Request $venta): string => $venta->header('Authorization')[0])->unique())->toHaveCount(3);

    $ajuste = MovimientoInventario::sole();
    expect($ajuste)->tipo->value->toBe('ajuste')->cantidad->toBe(-4)->stock_resultante->toBe(1)
        ->user_id->toBe($this->administrador->id);
    expect(PersonalAccessToken::count())->toBe(0);
});

it('does not adjust the stock when the product already has one unit', function () {
    $producto = Producto::factory()->create(['stock' => 1]);
    Cliente::factory()->create();
    usuarioConRol(Rol::Vendedor);
    simularApi('*/api/ventas', 201, ['data' => ['numero' => '001-001-000000001']], fn () => $producto->update(['stock' => 0]));

    $this->postJson('/api/pruebas/venta-simultanea', ['producto_id' => $producto->id, 'peticiones' => 2])
        ->assertOk()
        ->assertJsonPath('data.correcta', true);

    expect(MovimientoInventario::count())->toBe(0);
});

it('reports the sales test as failed when the requests cannot reach the server', function () {
    Producto::factory()->create(['stock' => 1]);
    Cliente::factory()->create();
    usuarioConRol(Rol::Vendedor);
    Http::preventStrayRequests();
    Http::fake(['*/api/ventas' => Http::failedConnection()]);

    $response = $this->postJson('/api/pruebas/venta-simultanea', ['peticiones' => 3]);

    $response->assertOk()
        ->assertJsonPath('data.aceptadas', 0)
        ->assertJsonPath('data.errores', 3)
        ->assertJsonPath('data.correcta', false)
        ->assertJsonPath('data.resultados.0.status', 0);
    expect(PersonalAccessToken::count())->toBe(0);
});

it('requires an active seller for the sales test', function () {
    Producto::factory()->create();
    Cliente::factory()->create();
    usuarioConRol(Rol::Vendedor)->update(['activo' => false]);
    Http::preventStrayRequests();

    $this->postJson('/api/pruebas/venta-simultanea')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['producto_id' => 'La prueba necesita al menos un producto, un cliente y un vendedor activos.']);
});

it('sends simultaneous edits with the same version without changing the product data', function () {
    $producto = Producto::factory()->create(['precio' => 52.37, 'porcentaje_iva' => 15, 'version' => 3]);
    simularApi("*/api/productos/{$producto->id}", 200, ['data' => []], fn () => $producto->update(['version' => 4]));

    $response = $this->postJson('/api/pruebas/edicion-simultanea', ['producto_id' => $producto->id, 'peticiones' => 4]);

    $response->assertOk()
        ->assertJsonPath('data.version_inicial', 3)
        ->assertJsonPath('data.version_final', 4)
        ->assertJsonPath('data.aceptadas', 1)
        ->assertJsonPath('data.rechazadas', 3)
        ->assertJsonPath('data.correcta', true)
        ->assertJsonPath('data.resultados.0.usuario.id', $this->administrador->id);

    Http::assertSentCount(4);
    Http::assertSent(fn (Request $edicion): bool => $edicion->method() === 'PUT' && $edicion->data() === [
        'categoria_id' => $producto->categoria_id,
        'codigo' => $producto->codigo,
        'nombre' => $producto->nombre,
        'activo' => true,
        'precio' => 52.37,
        'porcentaje_iva' => 15.0,
        'version' => 3,
    ]);
    expect(PersonalAccessToken::count())->toBe(0);
});

it('rejects an inactive product and an out of range number of requests', function (string $ruta) {
    $producto = Producto::factory()->inactivo()->create();
    Http::preventStrayRequests();

    $this->postJson("/api/pruebas/{$ruta}", ['producto_id' => $producto->id, 'peticiones' => 51])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'producto_id' => 'The selected producto id is invalid.',
            'peticiones' => 'The peticiones field must not be greater than 50.',
        ]);
})->with(['venta-simultanea', 'edicion-simultanea']);

it('forbids sellers from running the tests', function () {
    actingAsRol(Rol::Vendedor);

    $this->postJson('/api/pruebas/venta-simultanea')->assertForbidden();
});

it('requires authentication to run the tests', function () {
    $this->app['auth']->forgetGuards();

    $this->postJson('/api/pruebas/edicion-simultanea')->assertUnauthorized();
});
