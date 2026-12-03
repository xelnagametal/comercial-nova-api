#!/usr/bin/env bash
# Prueba de los veinte vendedores: deja un producto con una sola unidad y lanza N ventas
# simultáneas de esa unidad. Solo una debe responder 201; las demás, 409 (stock insuficiente).
# El stock final debe quedar en 0.
#
# Todas las ventas usan el token de un mismo vendedor porque el login admite 6 intentos por
# minuto; para el bloqueo de filas da igual quién vende, lo que importa es la simultaneidad.
#
# Se ejecuta desde la máquina de quien hace la prueba (bash, curl, xargs y php) contra la URL
# indicada; no necesita estar en el servidor.
#
# Requiere la base sembrada (php artisan migrate:fresh --seed): admin@nova.com y vendedores
# con la contraseña "password". Para que la prueba sea real use MySQL (SQLite serializa
# las escrituras) y un servidor con varios procesos. En local:
#   PHP_CLI_SERVER_WORKERS=20 php artisan serve --no-reload
#
# Cada ejecución deja en 1 el stock del primer producto activo y registra una venta.
#
# Uso: tests/Concurrencia/demo-concurrencia.sh [URL_BASE] [PETICIONES]
#   bash tests/Concurrencia/demo-concurrencia.sh http://127.0.0.1:8000 20
#   bash tests/Concurrencia/demo-concurrencia.sh https://comercial-nova-api.wasmer.app 20
set -euo pipefail

BASE="${1:-http://127.0.0.1:8000}"
REQUESTS="${2:-20}"
JSON=(-H 'Accept: application/json' -H 'Content-Type: application/json')

# Lee un valor del JSON que llega por la entrada estándar, p. ej. json '["data"][0]["id"]'.
json() { php -r 'echo json_decode(stream_get_contents(STDIN), true)'"$1"';'; }

login() {
  curl -s -X POST "$BASE/api/login" "${JSON[@]}" \
    -d "{\"email\":\"$1\",\"password\":\"${2:-password}\",\"device_name\":\"demo-concurrencia\"}" | json '["token"]'
}

ADMIN_TOKEN=$(login admin@nova.com admin123)
ADMIN=(-H "Authorization: Bearer $ADMIN_TOKEN")

PRODUCT=$(curl -s "${JSON[@]}" "${ADMIN[@]}" "$BASE/api/productos?activo=1&per_page=1")
PRODUCT_ID=$(echo "$PRODUCT" | json '["data"][0]["id"]')
PRODUCT_CODE=$(echo "$PRODUCT" | json '["data"][0]["codigo"]')
STOCK=$(echo "$PRODUCT" | json '["data"][0]["stock"]')
CLIENT_ID=$(curl -s "${JSON[@]}" "${ADMIN[@]}" "$BASE/api/clientes?activo=1&per_page=1" | json '["data"][0]["id"]')

if [ "$STOCK" -ne 1 ]; then
  curl -s -o /dev/null -X POST "$BASE/api/movimientos-inventario" "${JSON[@]}" "${ADMIN[@]}" \
    -d "{\"producto_id\":$PRODUCT_ID,\"tipo\":\"ajuste\",\"cantidad\":$((1 - STOCK)),\"motivo\":\"Demo de concurrencia: dejar una unidad\"}"
fi

echo "Producto $PRODUCT_CODE (id $PRODUCT_ID), stock antes: $(curl -s "${JSON[@]}" "${ADMIN[@]}" "$BASE/api/productos/$PRODUCT_ID" | json '["data"]["stock"]')"

SELLER_EMAIL=$(curl -s "${JSON[@]}" "${ADMIN[@]}" "$BASE/api/users?per_page=100" \
  | php -r 'foreach (json_decode(stream_get_contents(STDIN), true)["data"] as $u) { if (in_array("vendedor", $u["roles"]) && $u["activo"]) { echo $u["email"]; break; } }')
SELLER=(-H "Authorization: Bearer $(login "$SELLER_EMAIL")")

echo "Lanzando $REQUESTS ventas simultáneas de 1 unidad como $SELLER_EMAIL..."

PAYLOAD="{\"cliente_id\":$CLIENT_ID,\"forma_pago\":\"efectivo\",\"items\":[{\"producto_id\":$PRODUCT_ID,\"cantidad\":1}]}"
seq "$REQUESTS" | xargs -P "$REQUESTS" -I{} curl -s -o /dev/null -w '%{http_code}\n' \
  -X POST "$BASE/api/ventas" "${JSON[@]}" "${SELLER[@]}" -d "$PAYLOAD" \
  | sort | uniq -c | awk '{print "  HTTP " $2 ": " $1 " respuestas"}'

echo "Stock después: $(curl -s "${JSON[@]}" "${ADMIN[@]}" "$BASE/api/productos/$PRODUCT_ID" | json '["data"]["stock"]')"
echo "Ventas registradas en el kardex del producto: $(curl -s "${JSON[@]}" "${ADMIN[@]}" "$BASE/api/movimientos-inventario?producto_id=$PRODUCT_ID&tipo=venta&desde=$(date +%F)&per_page=100" | json '["meta"]["total"]') (hoy)"
