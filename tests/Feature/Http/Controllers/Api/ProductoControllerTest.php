<?php

use App\Enums\Rol;
use App\Models\Categoria;
use App\Models\Producto;

/**
 * Payload válido para crear un producto en la categoría indicada, con los cambios indicados.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function productoPayload(Categoria $categoria, array $overrides = []): array
{
    return [
        'categoria_id' => $categoria->id,
        'codigo' => 'PRD-00001',
        'nombre' => 'Agua sin gas 500 ml',
        'precio' => 0.75,
        'porcentaje_iva' => 15,
        ...$overrides,
    ];
}

/**
 * PNG de 1x1 píxel como data URI en base 64.
 */
const IMAGEN_PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

beforeEach(function () {
    actingAsRol(Rol::Administrador);
});

it('lists products with their category, ordered by name and paginated', function () {
    $categoria = Categoria::factory()->create(['nombre' => 'Bebidas']);
    Producto::factory()->for($categoria)->create(['nombre' => 'Jugo']);
    Producto::factory()->for($categoria)->create(['nombre' => 'Agua']);

    $response = $this->getJson('/api/productos?per_page=1');

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.nombre', 'Agua')
        ->assertJsonPath('data.0.categoria.nombre', 'Bebidas')
        ->assertJsonPath('meta.total', 2);
});

it('searches products by name or code and filters them by category and status', function () {
    $laptops = Categoria::factory()->create();
    $buscado = Producto::factory()->for($laptops)->create(['nombre' => 'Laptop Lenovo IdeaPad', 'codigo' => 'P-001']);
    Producto::factory()->for($laptops)->create(['nombre' => 'Mouse Logitech', 'codigo' => 'P-LENOVO']);
    Producto::factory()->for($laptops)->inactivo()->create(['nombre' => 'Laptop Lenovo vieja']);
    Producto::factory()->create(['nombre' => 'Lenovo Tab']);

    $porNombre = $this->getJson("/api/productos?search=lenovo&categoria_id={$laptops->id}&activo=1");
    $porCodigo = $this->getJson('/api/productos?search=P-001');

    $porNombre->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.id', $buscado->id);
    $porCodigo->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $buscado->id);
});

it('shows a product with its category', function () {
    $producto = Producto::factory()->create();

    $response = $this->getJson("/api/productos/{$producto->id}");

    $response->assertOk()
        ->assertJsonPath('data.codigo', $producto->codigo)
        ->assertJsonPath('data.categoria.id', $producto->categoria_id);
});

it('creates a product with no stock and version 1, ignoring a sent stock', function () {
    $categoria = Categoria::factory()->create();

    $response = $this->postJson('/api/productos', productoPayload($categoria, ['stock' => 50]));

    $response->assertCreated()
        ->assertJsonPath('data.codigo', 'PRD-00001')
        ->assertJsonPath('data.precio', '0.75')
        ->assertJsonPath('data.stock', 0)
        ->assertJsonPath('data.version', 1);
    $this->assertDatabaseHas('productos', ['codigo' => 'PRD-00001', 'stock' => 0]);
});

it('creates a product with a base64 image', function () {
    $categoria = Categoria::factory()->create();

    $response = $this->postJson('/api/productos', productoPayload($categoria, ['imagen' => IMAGEN_PNG]));

    $response->assertCreated()->assertJsonPath('data.imagen', IMAGEN_PNG);
    $this->assertDatabaseHas('productos', ['codigo' => 'PRD-00001', 'imagen' => IMAGEN_PNG]);
});

it('creates a product without image', function () {
    $categoria = Categoria::factory()->create();

    $response = $this->postJson('/api/productos', productoPayload($categoria));

    $response->assertCreated()->assertJsonPath('data.imagen', null);
});

it('requires the product fields', function () {
    $response = $this->postJson('/api/productos', []);

    $response->assertUnprocessable()->assertJsonValidationErrors([
        'categoria_id' => 'The categoria id field is required.',
        'codigo' => 'The codigo field is required.',
        'nombre' => 'The nombre field is required.',
        'precio' => 'The precio field is required.',
        'porcentaje_iva' => 'The porcentaje iva field is required.',
    ]);
});

it('rejects invalid product values', function (Closure $overrides, string $field, string $message) {
    $categoria = Categoria::factory()->create();
    Producto::factory()->create(['codigo' => 'PRD-99999']);

    $response = $this->postJson('/api/productos', productoPayload($categoria, $overrides()));

    $response->assertUnprocessable()->assertJsonValidationErrors([$field => $message]);
})->with([
    'deleted category' => [
        fn () => ['categoria_id' => tap(Categoria::factory()->create())->delete()->id],
        'categoria_id',
        'The selected categoria id is invalid.',
    ],
    'duplicated code' => [
        fn () => ['codigo' => 'PRD-99999'],
        'codigo',
        'The codigo has already been taken.',
    ],
    'negative price' => [
        fn () => ['precio' => -1],
        'precio',
        'The precio field must be at least 0.',
    ],
    'price with three decimals' => [
        fn () => ['precio' => 1.255],
        'precio',
        'The precio field must have 0-2 decimal places.',
    ],
    'VAT rate other than 0 or 15' => [
        fn () => ['porcentaje_iva' => 12],
        'porcentaje_iva',
        'The selected porcentaje iva is invalid.',
    ],
    'image that is not a data URI' => [
        fn () => ['imagen' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='],
        'imagen',
        'El campo imagen debe ser una imagen en base 64 con formato data:image/<tipo>;base64,<datos>.',
    ],
    'image of an unsupported type' => [
        fn () => ['imagen' => 'data:image/bmp;base64,Qk0='],
        'imagen',
        'El campo imagen debe ser una imagen JPEG, PNG, WEBP o GIF.',
    ],
    'image with invalid base64' => [
        fn () => ['imagen' => 'data:image/png;base64,¡no es base64!'],
        'imagen',
        'El campo imagen no contiene base 64 válido.',
    ],
    'image content that is not an image' => [
        fn () => ['imagen' => 'data:image/png;base64,'.base64_encode('texto plano')],
        'imagen',
        'El campo imagen no contiene una imagen válida del tipo declarado.',
    ],
    'image whose content does not match the declared type' => [
        fn () => ['imagen' => str_replace('image/png', 'image/jpeg', IMAGEN_PNG)],
        'imagen',
        'El campo imagen no contiene una imagen válida del tipo declarado.',
    ],
    'image larger than 2 MB' => [
        fn () => ['imagen' => 'data:image/png;base64,'.base64_encode(str_repeat('a', 2048 * 1024 + 1))],
        'imagen',
        'El campo imagen no debe superar los 2048 KB.',
    ],
]);

it('updates a product and increments its version', function () {
    $producto = Producto::factory()->create(['stock' => 20, 'version' => 3]);

    $response = $this->putJson("/api/productos/{$producto->id}", productoPayload($producto->categoria, [
        'codigo' => $producto->codigo,
        'nombre' => 'Agua con gas 500 ml',
        'version' => 3,
    ]));

    $response->assertOk()
        ->assertJsonPath('data.nombre', 'Agua con gas 500 ml')
        ->assertJsonPath('data.version', 4)
        ->assertJsonPath('data.stock', 20);
    expect($producto->refresh())
        ->nombre->toBe('Agua con gas 500 ml')
        ->version->toBe(4)
        ->stock->toBe(20);
});

it('keeps the image when updating a product without sending it', function () {
    $producto = Producto::factory()->create(['imagen' => IMAGEN_PNG]);

    $response = $this->putJson("/api/productos/{$producto->id}", productoPayload($producto->categoria, [
        'codigo' => $producto->codigo,
        'version' => 1,
    ]));

    $response->assertOk()->assertJsonPath('data.imagen', IMAGEN_PNG);
});

it('removes the image when updating a product with a null image', function () {
    $producto = Producto::factory()->create(['imagen' => IMAGEN_PNG]);

    $response = $this->putJson("/api/productos/{$producto->id}", productoPayload($producto->categoria, [
        'codigo' => $producto->codigo,
        'imagen' => null,
        'version' => 1,
    ]));

    $response->assertOk()->assertJsonPath('data.imagen', null);
    expect($producto->refresh()->imagen)->toBeNull();
});

it('requires the version when updating a product', function () {
    $producto = Producto::factory()->create();

    $response = $this->putJson("/api/productos/{$producto->id}", productoPayload($producto->categoria, [
        'codigo' => $producto->codigo,
    ]));

    $response->assertUnprocessable()->assertJsonValidationErrors([
        'version' => 'The version field is required.',
    ]);
});

it('returns 409 when the product was modified by someone else', function () {
    $producto = Producto::factory()->create(['nombre' => 'Original', 'version' => 2]);

    $response = $this->putJson("/api/productos/{$producto->id}", productoPayload($producto->categoria, [
        'codigo' => $producto->codigo,
        'nombre' => 'Cambio con versión vieja',
        'version' => 1,
    ]));

    $response->assertConflict()->assertJsonPath(
        'message',
        'El producto fue modificado por otro usuario. Vuelva a cargarlo e intente de nuevo.',
    );
    expect($producto->refresh())
        ->nombre->toBe('Original')
        ->version->toBe(2);
});

it('soft deletes a product', function () {
    $producto = Producto::factory()->create();

    $response = $this->deleteJson("/api/productos/{$producto->id}");

    $response->assertNoContent();
    $this->assertSoftDeleted($producto);
});

it('lets a vendedor see products but not edit them', function () {
    actingAsRol(Rol::Vendedor);
    $producto = Producto::factory()->create(['nombre' => 'Original']);

    $this->getJson("/api/productos/{$producto->id}")->assertOk();
    $this->putJson("/api/productos/{$producto->id}", productoPayload($producto->categoria, [
        'codigo' => $producto->codigo,
        'nombre' => 'Cambio',
        'version' => 1,
    ]))->assertForbidden();

    expect($producto->refresh()->nombre)->toBe('Original');
});

it('returns 401 without a token', function (string $method, string $uri) {
    $this->app['auth']->forgetGuards();

    $response = $this->json($method, $uri);

    $response->assertUnauthorized();
})->with([
    'GET /api/productos' => ['GET', '/api/productos'],
    'POST /api/productos' => ['POST', '/api/productos'],
    'PUT /api/productos/1' => ['PUT', '/api/productos/1'],
    'DELETE /api/productos/1' => ['DELETE', '/api/productos/1'],
]);
