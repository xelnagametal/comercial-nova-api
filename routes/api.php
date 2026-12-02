<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CategoriaController;
use App\Http\Controllers\Api\ClienteController;
use App\Http\Controllers\Api\MovimientoInventarioController;
use App\Http\Controllers\Api\PermisoController;
use App\Http\Controllers\Api\ProductoController;
use App\Http\Controllers\Api\PruebaConcurrenciaController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\VentaController;
use Illuminate\Support\Facades\Route;

// Ruta pública con límite de intentos contra fuerza bruta.
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:6,1');

// Rutas protegidas por token Bearer.
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // Maestros: cada acción exige el permiso {recurso}.{accion}.
    Route::apiResource('users', UserController::class)
        ->middlewareFor(['index', 'show'], 'can:usuarios.ver')
        ->middlewareFor('store', 'can:usuarios.crear')
        ->middlewareFor('update', 'can:usuarios.editar')
        ->middlewareFor('destroy', 'can:usuarios.eliminar');

    Route::apiResource('roles', RoleController::class)
        ->middlewareFor(['index', 'show'], 'can:roles.ver')
        ->middlewareFor('store', 'can:roles.crear')
        ->middlewareFor('update', 'can:roles.editar')
        ->middlewareFor('destroy', 'can:roles.eliminar');

    // Catálogo de permisos de solo lectura (se definen en el enum Permiso).
    Route::get('/permisos', [PermisoController::class, 'index'])->middleware('can:permisos.ver');

    Route::apiResource('categorias', CategoriaController::class)
        ->middlewareFor(['index', 'show'], 'can:categorias.ver')
        ->middlewareFor('store', 'can:categorias.crear')
        ->middlewareFor('update', 'can:categorias.editar')
        ->middlewareFor('destroy', 'can:categorias.eliminar');

    Route::apiResource('clientes', ClienteController::class)
        ->middlewareFor(['index', 'show'], 'can:clientes.ver')
        ->middlewareFor('store', 'can:clientes.crear')
        ->middlewareFor('update', 'can:clientes.editar')
        ->middlewareFor('destroy', 'can:clientes.eliminar');

    Route::apiResource('productos', ProductoController::class)
        ->middlewareFor(['index', 'show'], 'can:productos.ver')
        ->middlewareFor('store', 'can:productos.crear')
        ->middlewareFor('update', 'can:productos.editar')
        ->middlewareFor('destroy', 'can:productos.eliminar');

    // Ventas: registrar una venta emite una factura; se anula sin borrarla.
    Route::apiResource('ventas', VentaController::class)
        ->only(['index', 'show', 'store'])
        ->parameters(['ventas' => 'factura'])
        ->middlewareFor(['index', 'show'], 'can:ventas.ver')
        ->middlewareFor('store', 'can:ventas.crear');

    Route::post('/ventas/{factura}/anular', [VentaController::class, 'anular'])->middleware('can:ventas.anular');

    // Kardex: entradas y ajustes manuales; las ventas y anulaciones se registran solas.
    Route::get('/movimientos-inventario', [MovimientoInventarioController::class, 'index'])->middleware('can:inventario.ver');
    Route::post('/movimientos-inventario', [MovimientoInventarioController::class, 'store'])->middleware('can:inventario.ajustar');

    // Pruebas de concurrencia contra la propia API, para mostrarlas desde el frontend.
    Route::middleware('can:pruebas.ejecutar')->prefix('pruebas')->group(function () {
        Route::post('/venta-simultanea', [PruebaConcurrenciaController::class, 'ventaSimultanea']);
        Route::post('/edicion-simultanea', [PruebaConcurrenciaController::class, 'edicionSimultanea']);
    });
});
