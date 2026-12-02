<?php

namespace App\Services;

use App\Enums\Rol;
use App\Enums\TipoMovimiento;
use App\Models\Cliente;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\NewAccessToken;

/**
 * Pruebas de concurrencia que se ejecutan contra la propia API, para mostrarlas desde el frontend.
 *
 * Cada prueba envía N peticiones HTTP reales y simultáneas (Http::pool) a la URL del servidor que
 * atiende la petición, con tokens de Sanctum creados para la prueba y revocados al terminar. Así
 * las peticiones pasan por los mismos middleware, validaciones y bloqueos que las de un usuario.
 *
 * El servidor debe atender varias peticiones a la vez: en local, con
 * PHP_CLI_SERVER_WORKERS=20 php artisan serve --no-reload. Con un solo proceso las peticiones
 * esperan a que termine la prueba y fallan por tiempo de espera.
 */
class PruebaConcurrenciaService
{
    /**
     * Segundos que puede tardar cada petición de la prueba.
     */
    private const int TIEMPO_MAXIMO = 30;

    public function __construct(private InventarioService $inventario) {}

    /**
     * Deja el producto con una unidad y lanza N ventas simultáneas de esa unidad, repartidas entre
     * los vendedores activos. Solo una debe responder 201; las demás, 409, y el stock queda en 0.
     *
     * @return array{producto: array{id: int, codigo: string, nombre: string}, peticiones: int, stock_inicial: int, stock_final: int, aceptadas: int, rechazadas: int, errores: int, correcta: bool, facturas: list<string>, resultados: list<array<string, mixed>>}
     */
    public function ventaSimultanea(string $urlApi, User $administrador, ?Producto $producto, int $peticiones): array
    {
        $producto ??= Producto::query()->where('activo', true)->orderBy('id')->first();
        $cliente = Cliente::query()->where('activo', true)->orderBy('id')->first();
        $vendedores = User::role(Rol::Vendedor->value)->where('activo', true)->orderBy('id')->limit($peticiones)->get();

        if ($producto === null || $cliente === null || $vendedores->isEmpty()) {
            throw ValidationException::withMessages([
                'producto_id' => 'La prueba necesita al menos un producto, un cliente y un vendedor activos.',
            ]);
        }

        if ($producto->stock !== 1) {
            $this->inventario->registrarMovimientoManual(
                $producto,
                TipoMovimiento::Ajuste,
                1 - $producto->stock,
                'Prueba de concurrencia: dejar una unidad',
                $administrador,
            );
        }

        $pedido = [
            'cliente_id' => $cliente->id,
            'forma_pago' => 'efectivo',
            'items' => [['producto_id' => $producto->id, 'cantidad' => 1]],
        ];

        /** @var Collection<int, User> $asignados */
        $asignados = Collection::times($peticiones, fn (int $numero): User => $vendedores[($numero - 1) % $vendedores->count()]);
        $respuestas = $this->enviarSimultaneas(
            $asignados,
            fn (Pool $pool, string $token) => $this->cliente($pool, $urlApi, $token)->post('ventas', $pedido),
        );

        $resultados = $asignados->values()->map(fn (User $vendedor, int $indice): array => [
            'numero' => $indice + 1,
            'usuario' => ['id' => $vendedor->id, 'name' => $vendedor->name],
            ...$this->resumir($respuestas[$indice]),
            'factura' => $respuestas[$indice] instanceof Response && $respuestas[$indice]->created()
                ? $respuestas[$indice]->json('data.numero')
                : null,
        ])->all();

        $aceptadas = $this->contar($resultados, 201);
        $rechazadas = $this->contar($resultados, 409);
        $stockFinal = $producto->refresh()->stock;

        return [
            'producto' => $this->producto($producto),
            'peticiones' => $peticiones,
            'stock_inicial' => 1,
            'stock_final' => $stockFinal,
            'aceptadas' => $aceptadas,
            'rechazadas' => $rechazadas,
            'errores' => $peticiones - $aceptadas - $rechazadas,
            'correcta' => $aceptadas === 1 && $rechazadas === $peticiones - 1 && $stockFinal === 0,
            'facturas' => array_values(array_filter(array_column($resultados, 'factura'))),
            'resultados' => $resultados,
        ];
    }

    /**
     * Lanza N ediciones simultáneas del producto, todas con la versión leída al empezar. Solo una
     * debe responder 200; las demás, 409, y la versión sube exactamente en uno.
     *
     * Cada edición reenvía los datos actuales del producto, así que la prueba no cambia el catálogo.
     *
     * @return array{producto: array{id: int, codigo: string, nombre: string}, peticiones: int, version_inicial: int, version_final: int, aceptadas: int, rechazadas: int, errores: int, correcta: bool, resultados: list<array<string, mixed>>}
     */
    public function edicionSimultanea(string $urlApi, User $editor, ?Producto $producto, int $peticiones): array
    {
        $producto ??= Producto::query()->where('activo', true)->orderBy('id')->first();

        if ($producto === null) {
            throw ValidationException::withMessages([
                'producto_id' => 'La prueba necesita al menos un producto activo.',
            ]);
        }

        $versionInicial = $producto->version;
        $edicion = [
            ...$producto->only(['categoria_id', 'codigo', 'nombre', 'activo']),
            'precio' => (float) $producto->precio,
            'porcentaje_iva' => (float) $producto->porcentaje_iva,
            'version' => $versionInicial,
        ];

        /** @var Collection<int, User> $asignados */
        $asignados = Collection::times($peticiones, fn (): User => $editor);
        $respuestas = $this->enviarSimultaneas(
            $asignados,
            fn (Pool $pool, string $token) => $this->cliente($pool, $urlApi, $token)->put("productos/{$producto->id}", $edicion),
        );

        $resultados = $asignados->values()->map(fn (User $usuario, int $indice): array => [
            'numero' => $indice + 1,
            'usuario' => ['id' => $usuario->id, 'name' => $usuario->name],
            ...$this->resumir($respuestas[$indice]),
        ])->all();

        $aceptadas = $this->contar($resultados, 200);
        $rechazadas = $this->contar($resultados, 409);
        $versionFinal = $producto->refresh()->version;

        return [
            'producto' => $this->producto($producto),
            'peticiones' => $peticiones,
            'version_inicial' => $versionInicial,
            'version_final' => $versionFinal,
            'aceptadas' => $aceptadas,
            'rechazadas' => $rechazadas,
            'errores' => $peticiones - $aceptadas - $rechazadas,
            'correcta' => $aceptadas === 1 && $rechazadas === $peticiones - 1 && $versionFinal === $versionInicial + 1,
            'resultados' => $resultados,
        ];
    }

    /**
     * Crea un token por usuario, envía una petición por elemento a la vez y revoca los tokens.
     *
     * @param  Collection<int, User>  $usuarios  Un elemento por petición; un usuario puede repetirse.
     * @param  callable(Pool, string): mixed  $peticion
     * @return array<int, Response|ConnectionException>
     */
    private function enviarSimultaneas(Collection $usuarios, callable $peticion): array
    {
        /** @var Collection<int, NewAccessToken> $tokens */
        $tokens = $usuarios->unique('id')->mapWithKeys(fn (User $usuario): array => [
            $usuario->id => $usuario->createToken('prueba-concurrencia'),
        ]);

        try {
            return Http::pool(fn (Pool $pool): array => $usuarios
                ->values()
                ->map(fn (User $usuario) => $peticion($pool, $tokens[$usuario->id]->plainTextToken))
                ->all());
        } finally {
            $tokens->each(fn (NewAccessToken $token) => $token->accessToken->delete());
        }
    }

    /**
     * Petición JSON autenticada contra la API, con tiempo de espera acotado.
     */
    private function cliente(Pool $pool, string $urlApi, string $token): PendingRequest
    {
        return $pool->baseUrl($urlApi)
            ->acceptJson()
            ->withToken($token)
            ->connectTimeout(5)
            ->timeout(self::TIEMPO_MAXIMO);
    }

    /**
     * Código HTTP, duración y mensaje de una respuesta (status 0 si no hubo conexión).
     *
     * @return array{status: int, duracion_ms: int|null, mensaje: string|null}
     */
    private function resumir(Response|ConnectionException $respuesta): array
    {
        if ($respuesta instanceof ConnectionException) {
            return ['status' => 0, 'duracion_ms' => null, 'mensaje' => $respuesta->getMessage()];
        }

        $segundos = $respuesta->handlerStats()['total_time'] ?? null;

        return [
            'status' => $respuesta->status(),
            'duracion_ms' => $segundos === null ? null : (int) round($segundos * 1000),
            'mensaje' => $respuesta->json('message'),
        ];
    }

    /**
     * @param  list<array{status: int}>  $resultados
     */
    private function contar(array $resultados, int $status): int
    {
        return count(array_filter($resultados, fn (array $resultado): bool => $resultado['status'] === $status));
    }

    /**
     * @return array{id: int, codigo: string, nombre: string}
     */
    private function producto(Producto $producto): array
    {
        return $producto->only(['id', 'codigo', 'nombre']);
    }
}
