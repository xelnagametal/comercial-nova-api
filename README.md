# Comercial Nova API

API REST construida con Laravel 13 y autenticada con tokens Bearer de [Laravel Sanctum](https://laravel.com/docs/sanctum). No usa sesión ni cookies: cada cliente recibe un Personal Access Token que envía en el header `Authorization`.

## Stack

| Componente | Versión |
| --- | --- |
| PHP | 8.5 (los paquetes bloqueados exigen 8.4.1 o superior) |
| Laravel | 13 |
| Laravel Sanctum | 4 |
| spatie/laravel-permission | 8 |
| Pest | 5 |
| Base de datos | SQLite por defecto |
| Node | 24 (Vite 8 y Tailwind CSS 4) |

## Instalación

```bash
git clone git@github.com:xelnagametal/comercial-nova-api.git
cd comercial-nova-api
composer run setup
```

`composer run setup` instala las dependencias de PHP y Node, crea `.env` a partir de `.env.example`, genera `APP_KEY`, ejecuta las migraciones y compila los assets.

La configuración por defecto usa SQLite (`database/database.sqlite`). Para otro motor, edita las variables `DB_*` de `.env` y vuelve a ejecutar `php artisan migrate`.

## Desarrollo

```bash
composer run dev
```

Levanta los procesos de desarrollo. La API queda disponible en `http://localhost:8000/api`.

Si solo necesitas el servidor HTTP, usa `php artisan serve`.

## Datos de prueba

```bash
php artisan migrate:fresh --seed
```

Borra la base y la vuelve a llenar con los datos de una tienda de tecnología. En producción solo debe ejecutarse para reiniciar la demo.

| Datos | Detalle |
| --- | --- |
| Usuarios | Un administrador (`admin@example.com` / `password`) y 20 vendedores (contraseña `password`), con sus roles y permisos |
| Categorías | Laptops, Celulares, Tablets, Audio, Monitores, Impresoras y Accesorios |
| Productos | 35 productos con código por categoría (`LAP-001`, `CEL-001`, `ACC-001`...), precio sin IVA e IVA 15 %. Algunos quedan con poco stock y dos agotados (`LAP-006`, `IMP-003`) para mostrar las alertas. Cada uno con stock tiene un movimiento "Inventario inicial" de hace 4 meses |
| Fotos | `database/seeders/fotos/{codigo}.webp` (800 px, fondo blanco), guardadas en `imagen` como data URI, igual que las que sube el frontend. Si falta la foto de un código, el producto queda sin imagen |
| Clientes | `CONSUMIDOR FINAL` (RUC `9999999999999`) para las ventas sin datos del comprador, más 24 clientes con cédula, RUC o pasaporte (2 inactivos) |
| Facturas | 30 facturas de los últimos 3 meses, numeradas en orden de fecha (la `001-001-000000001` es la más antigua), con su stock descontado y sus movimientos `venta`, así que el kardex cuadra por fecha |

Las fotos son las oficiales de cada fabricante, usadas solo para la demo de este proyecto de clase; la de `AUD-002` es una ilustración genérica porque la oficial no se pudo descargar.

La zona horaria de la aplicación es `America/Guayaquil`: las fechas se guardan y los filtros `desde`/`hasta` se interpretan en hora de Ecuador. En las respuestas JSON las fechas salen en ISO 8601 UTC.

## Endpoints

Todas las rutas llevan el prefijo `/api` y responden en JSON, también en los errores.

| Método | Ruta | Autenticación | Descripción |
| --- | --- | --- | --- |
| POST | `/api/login` | No | Valida credenciales y devuelve un token nuevo con los roles y permisos del usuario |
| GET | `/api/me` | Bearer | Devuelve el usuario dueño del token con sus roles y permisos |
| POST | `/api/logout` | Bearer | Revoca el token usado en la petición |
| GET | `/up` | No | Health check de Laravel |

`/api/login` admite 6 peticiones por minuto por IP; al superarlas responde `429`.

No hay registro público: los usuarios los crea un administrador desde `/api/users`.

### Login

```bash
curl -X POST http://localhost:8000/api/login \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{
    "email": "admin@example.com",
    "password": "password",
    "device_name": "postman"
  }'
```

Respuesta `200`:

```json
{
  "user": {
    "id": 1,
    "name": "Administrador",
    "email": "admin@example.com",
    "activo": true,
    "roles": ["administrador"],
    "permisos": ["categorias.crear", "categorias.editar", "..."],
    "created_at": "2026-11-23T15:04:05.000000Z",
    "updated_at": "2026-11-23T15:04:05.000000Z"
  },
  "token": "1|Xk3..."
}
```

Responde `422` con el mismo mensaje si el correo no existe, la contraseña es incorrecta, o el usuario está inactivo o eliminado.

### Rutas protegidas

```bash
curl http://localhost:8000/api/me \
  -H "Accept: application/json" \
  -H "Authorization: Bearer 1|Xk3..."
```

Sin token, o con un token vencido o revocado, la respuesta es `401`. Con token pero sin el permiso necesario, la respuesta es `403`.

`POST /api/logout` revoca únicamente el token de la petición y responde `204` sin cuerpo. Los tokens de otros dispositivos siguen activos.

### Maestros

`users`, `roles`, `categorias`, `clientes` y `productos` exponen el mismo CRUD:

| Método | Ruta | Permiso | Respuesta |
| --- | --- | --- | --- |
| GET | `/api/{recurso}?per_page=15&page=1` | `{recurso}.ver` | `200`, paginado con `data`, `links` y `meta` |
| POST | `/api/{recurso}` | `{recurso}.crear` | `201` |
| GET | `/api/{recurso}/{id}` | `{recurso}.ver` | `200` |
| PUT/PATCH | `/api/{recurso}/{id}` | `{recurso}.editar` | `200` |
| DELETE | `/api/{recurso}/{id}` | `{recurso}.eliminar` | `204`, borrado lógico (los roles se borran físicamente) |

- El permiso de `/api/users` usa el recurso `usuarios` (por ejemplo `usuarios.ver`).
- `per_page` vale 15 por defecto y se limita entre 1 y 100.
- **Filtros:** `GET /api/productos` acepta `search` (nombre o código), `categoria_id` y `activo`; `GET /api/clientes` acepta `search` (nombre o identificación) y `activo`.
- **Usuarios:** se envía `roles` con la lista completa de roles (al menos uno, por ejemplo `["vendedor"]`); al editar reemplaza los actuales, así que para revocar un rol basta con no enviarlo. Al editar, la contraseña es opcional. Desactivar (`activo: false`) o eliminar un usuario revoca sus tokens. Un usuario no puede eliminarse a sí mismo ni quitarse el rol `administrador` (`409`).
- **Roles:** se envía `name` y `permisos` con la lista completa de permisos del rol (puede ir vacía); al editar reemplaza los actuales y afecta a todos los usuarios con ese rol. El rol `administrador` no se puede editar ni eliminar, y no se puede eliminar un rol con usuarios (`409`).
- **Categorías:** no se puede eliminar una categoría con productos (`409`).
- **Productos:** no aceptan `stock` (entra con `POST /api/movimientos-inventario`). Al editar hay que enviar la `version` leída; si otro usuario lo modificó antes, responde `409` (bloqueo optimista). La `imagen` es opcional y se guarda en base 64 como data URI (JPEG, PNG, WEBP o GIF, máx. 2 MB); al editar, si no se envía se conserva y con `null` se elimina.

### Ventas

Registrar una venta emite una factura (tablas `facturas` y `detalle_facturas`). La lógica vive en `app/Services/VentaService.php`.

| Método | Ruta | Permiso | Respuesta |
| --- | --- | --- | --- |
| GET | `/api/ventas` | `ventas.ver` | `200`, paginado; filtros `numero`, `estado`, `cliente_id`, `user_id`, `desde`, `hasta` |
| POST | `/api/ventas` | `ventas.crear` | `201` con la factura y sus líneas; `409` si falta stock |
| GET | `/api/ventas/{id}` | `ventas.ver` | `200` con las líneas |
| POST | `/api/ventas/{id}/anular` | `ventas.anular` | `200`; `409` si ya estaba anulada |

```json
{
  "cliente_id": 1,
  "forma_pago": "efectivo",
  "observacion": null,
  "items": [{ "producto_id": 4, "cantidad": 2, "descuento": 0 }]
}
```

- **Stock y concurrencia:** en una transacción se bloquean las filas de los productos (`SELECT ... FOR UPDATE`, en orden de id), se verifica el stock, se emite la factura, se descuenta el stock y se registra un movimiento `venta` por línea. Si un producto no alcanza responde `409` con `productos` (stock disponible y cantidad pedida) y no guarda nada. Con veinte ventas simultáneas de la última unidad, una responde `201` y diecinueve `409`.
- **Precios:** el precio y el IVA se toman del producto guardado; la petición solo envía cantidades y descuentos por línea (en dólares, sin superar el importe de la línea).
- **Número de factura:** `001-001-000000123`, secuencial y sin huecos. Sale de la fila `facturas` de la tabla `secuenciales`, bloqueada dentro de la misma transacción.
- **Visibilidad:** con `ventas.ver_todas` se ven todas las facturas; sin él, solo las propias (la de otro vendedor responde `404`).
- **Anular:** exige `motivo`; cambia el estado a `anulada` sin borrar la factura y devuelve las unidades con movimientos `anulacion`.

### Inventario (kardex)

| Método | Ruta | Permiso | Respuesta |
| --- | --- | --- | --- |
| GET | `/api/movimientos-inventario` | `inventario.ver` | `200`, paginado; filtros `producto_id`, `tipo`, `desde`, `hasta` |
| POST | `/api/movimientos-inventario` | `inventario.ajustar` | `201`; `409` si un ajuste deja el stock bajo cero |

- `tipo` es `entrada` (cantidad positiva) o `ajuste` (cantidad con signo y `motivo` obligatorio). Los movimientos `venta` y `anulacion` los registra la API.
- Los cambios de stock no suben la `version` del producto: vender no debe hacer fallar con `409` a quien corrige un precio al mismo tiempo.

### Roles y permisos

Los usuarios reciben permisos solo a través de sus roles (no hay permisos directos por usuario).

- **Permisos:** siguen el formato `{recurso}.{accion}` y están definidos en `app/Enums/Permiso.php`, porque cada uno debe estar verificado por una ruta. Son de solo lectura: `GET /api/permisos` (permiso `permisos.ver`) devuelve el catálogo agrupado por recurso, útil para pintar la matriz de permisos de un rol. Tras añadir uno, ejecuta `php artisan db:seed --class=RolesYPermisosSeeder`.
- **Roles:** se gestionan con el CRUD de `/api/roles`. Los roles por defecto están en `app/Enums/Rol.php`; el seeder siempre le da todos los permisos al `administrador`, pero a los demás roles solo les asigna sus permisos por defecto al crearlos, para no pisar los cambios hechos desde la API. Si el rol ya existía, solo le agrega los permisos por defecto que se acaban de crear (por ejemplo, `ventas.crear` al desplegar las ventas).

| Rol por defecto | Permisos |
| --- | --- |
| `administrador` | Todos (protegido) |
| `vendedor` | `categorias.ver`, `productos.ver`, `clientes.ver`, `clientes.crear`, `clientes.editar`, `ventas.ver`, `ventas.crear` |

### Tokens

- Cada login emite un token nuevo; un usuario puede tener varios a la vez.
- Los tokens vencen a las 24 horas (`expiration` en `config/sanctum.php`).
- El scheduler ejecuta `sanctum:prune-expired --hours=24` una vez al día para borrar los tokens vencidos. En local se activa con `php artisan schedule:work`; en producción hace falta un cron que ejecute `php artisan schedule:run` cada minuto.

## Tests

```bash
composer run test
```

Para ejecutar un archivo o un test concreto:

```bash
php artisan test --compact tests/Feature/Http/Controllers/Api/AuthControllerTest.php
php artisan test --compact --filter="returns 401 when no token is provided"
```

| Archivo | Qué cubre |
| --- | --- |
| `tests/Feature/Http/Controllers/Api/AuthControllerTest.php` | Login (con roles y permisos), `/api/me`, logout, usuarios inactivos o eliminados, vencimiento de tokens y límite de intentos |
| `tests/Feature/Http/Controllers/Api/UserControllerTest.php` | CRUD de usuarios, asignación de varios roles, revocación de tokens y acceso denegado a vendedores |
| `tests/Feature/Http/Controllers/Api/CategoriaControllerTest.php`, `ClienteControllerTest.php`, `ProductoControllerTest.php` | CRUD de los maestros, paginado, validaciones, permisos y bloqueo optimista de productos |
| `tests/Feature/Http/Controllers/Api/VentaControllerTest.php` | Registro de ventas (totales, stock, kardex, numeración), `409` sin stock sin guardar nada, validaciones, visibilidad por vendedor y anulación |
| `tests/Feature/Http/Controllers/Api/MovimientoInventarioControllerTest.php` | Kardex con filtros, entradas, ajustes, `409` con stock negativo y acceso denegado a vendedores |
| `tests/Feature/Http/Controllers/Api/RoleControllerTest.php`, `PermisoControllerTest.php` | CRUD de roles con sincronización de permisos, rol administrador protegido y catálogo de permisos |
| `tests/Feature/Database/RolesYPermisosSeederTest.php` | Permisos de cada rol, re-ejecución sin pisar cambios hechos por API y permisos nuevos para roles existentes |
| `tests/Unit/ArchTest.php` | Reglas de arquitectura: sin funciones de depuración ni funciones inseguras, y controladores que extienden el controlador base |

Los tests usan SQLite en memoria (ver `phpunit.xml`). SQLite no tiene bloqueo por fila, así que la concurrencia de ventas se comprueba contra MySQL con veinte peticiones simultáneas.

## Estilo de código

```bash
vendor/bin/pint --dirty
```

## Pruebas de concurrencia

Hay dos pruebas de los problemas críticos del caso: varios vendedores comprando a la vez la última unidad de un producto, y varios usuarios guardando a la vez el mismo producto. Se ejecutan en el servidor con un endpoint, así que el frontend (o Swagger) solo tiene que llamarlo y mostrar el resultado.

| Método | Ruta | Permiso | Qué hace |
| --- | --- | --- | --- |
| POST | `/api/pruebas/venta-simultanea` | `pruebas.ejecutar` | Deja el producto con 1 unidad y lanza N ventas simultáneas de esa unidad (20 por defecto), repartidas entre los vendedores activos |
| POST | `/api/pruebas/edicion-simultanea` | `pruebas.ejecutar` | Lanza N ediciones simultáneas del producto con la misma `version` (10 por defecto) |

Cuerpo opcional: `producto_id` (un producto activo; por defecto, el primero activo) y `peticiones` (de 2 a 50). Las dos responden `200` con un resumen en `data`:

```json
{
  "data": {
    "producto": { "id": 1, "codigo": "PRD-77791", "nombre": "Mouse inalámbrico" },
    "peticiones": 20,
    "stock_inicial": 1,
    "stock_final": 0,
    "aceptadas": 1,
    "rechazadas": 19,
    "errores": 0,
    "correcta": true,
    "facturas": ["001-001-000000031"],
    "resultados": [
      { "numero": 1, "usuario": { "id": 2, "name": "Ana" }, "status": 409, "duracion_ms": 495, "mensaje": "Stock insuficiente...", "factura": null }
    ]
  }
}
```

La edición devuelve `version_inicial` y `version_final` en lugar del stock y no incluye `facturas`. `correcta` es `true` cuando se acepta exactamente una petición, el resto recibe `409` y el stock queda en 0 (o la versión sube en uno).

Cómo funcionan:

- El servidor envía peticiones HTTP reales y simultáneas (`Http::pool`) a su propia API, en la misma URL por la que llegó la petición. Pasan por los mismos middleware, validaciones y bloqueos que las de un usuario.
- Cada vendedor recibe un token temporal de Sanctum que se revoca al terminar, así que la prueba no usa el login ni su límite de intentos.
- **Modifican datos reales.** La venta deja una factura emitida y el stock del producto en 0. La edición reenvía los datos actuales del producto y solo sube su `version`.
- El servidor debe atender varias peticiones a la vez. En local: MySQL (SQLite no bloquea filas) y `PHP_CLI_SERVER_WORKERS=20 php artisan serve --no-reload`. Con un solo proceso, las peticiones de la prueba esperan a que termine la propia prueba y fallan por tiempo de espera (30 s).

La misma prueba de ventas también se puede lanzar desde una terminal con el proyecto clonado (necesita `bash`, `curl`, `xargs` y `php`; hace dos logins):

```bash
bash tests/Concurrencia/demo-concurrencia.sh https://comercial-nova-api.wasmer.app 20
```

## Despliegue

El build de producción se define en el archivo `Anybuild`:

- Fija PHP 8.5, porque el valor por defecto de Anybuild (8.3) no cumple el mínimo de las dependencias.
- Ejecuta un script de Composer propio en lugar de `post-update-cmd`, que depende de un comando de Laravel Boost disponible solo en local.
- Ejecuta `php artisan migrate --force --seed --seeder=RolesYPermisosSeeder` después de cada despliegue, para crear los permisos nuevos del enum y dárselos al administrador. El seeder es idempotente y no pisa los permisos de otros roles editados desde la API. El hook no pasa por una shell, así que no admite `&&`: debe ser un único comando.
- `fakerphp/faker` está en `require` porque los seeders de datos de prueba usan factories también en producción.

Las variables de producción van en `.env.production`, que no se versiona.

## Estructura

```
app/Enums/                  Roles, permisos, estados de factura, formas de pago y tipos de movimiento
app/Exceptions/             Excepciones de negocio (stock insuficiente → 409)
app/Http/Controllers/Api/   Controladores de la API
app/Http/Requests/          Validación de los maestros, ventas y movimientos
app/Http/Resources/         Formato JSON de las respuestas
app/Models/                 Modelos Eloquent
app/Services/               Reglas de negocio de ventas e inventario, y pruebas de concurrencia
routes/api.php              Rutas de la API
routes/console.php          Tareas programadas
database/migrations/        Migraciones
database/factories/         Factories
database/seeders/           Seeders de datos de prueba
tests/                      Tests de Pest (Feature y Unit)
Anybuild                    Definición de build para el despliegue
```
