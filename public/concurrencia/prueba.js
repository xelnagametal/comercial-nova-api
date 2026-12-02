/**
 * Prueba de los veinte vendedores, ejecutada desde el navegador contra la API del mismo servidor.
 *
 * Deja en 1 el stock de un producto con un ajuste de inventario, inicia sesión como un vendedor y
 * lanza N ventas simultáneas de esa unidad. Solo una debe responder 201; las demás, 409. El stock
 * final debe quedar en 0. Es la misma prueba que tests/Concurrencia/demo-concurrencia.sh.
 *
 * Las ventas salen a la vez porque el navegador las envía con Promise.all sobre HTTP/2.
 */

/**
 * Error de la API con el código HTTP y el cuerpo de la respuesta.
 */
export class ErrorApi extends Error {
    constructor(mensaje, status, cuerpo) {
        super(mensaje);
        this.status = status;
        this.cuerpo = cuerpo;
    }
}

/**
 * Cliente mínimo de la API: JSON de ida y vuelta y token Bearer opcional.
 */
function crearApi(base, fetchFn) {
    return async function api(metodo, ruta, { token = null, cuerpo = null } = {}) {
        const headers = { Accept: 'application/json' };
        if (cuerpo !== null) {
            headers['Content-Type'] = 'application/json';
        }
        if (token !== null) {
            headers.Authorization = `Bearer ${token}`;
        }

        const respuesta = await fetchFn(`${base}/api${ruta}`, {
            method: metodo,
            headers,
            body: cuerpo === null ? undefined : JSON.stringify(cuerpo),
        });
        const texto = await respuesta.text();
        const datos = texto === '' ? null : JSON.parse(texto);

        return { status: respuesta.status, datos };
    };
}

/**
 * Lanza un ErrorApi si la respuesta no tiene el código esperado.
 */
function exigir(respuesta, esperado, paso) {
    if (respuesta.status !== esperado) {
        const detalle = respuesta.status === 429
            ? 'Demasiados intentos de login (máximo 6 por minuto). Espere un minuto y repita.'
            : (respuesta.datos?.message ?? 'Respuesta inesperada');
        throw new ErrorApi(`${paso}: HTTP ${respuesta.status}. ${detalle}`, respuesta.status, respuesta.datos);
    }

    return respuesta.datos;
}

/**
 * Fecha local en formato AAAA-MM-DD, para filtrar el kardex de hoy.
 */
function hoy() {
    const fecha = new Date();
    const dosDigitos = (n) => String(n).padStart(2, '0');

    return `${fecha.getFullYear()}-${dosDigitos(fecha.getMonth() + 1)}-${dosDigitos(fecha.getDate())}`;
}

/**
 * Ejecuta la prueba completa y devuelve el resumen.
 *
 * @param {object} opciones
 * @param {string} opciones.email Correo del administrador
 * @param {string} opciones.password Contraseña del administrador
 * @param {number} [opciones.peticiones=20] Ventas simultáneas
 * @param {number|null} [opciones.productoId=null] Producto a usar; por defecto, el primero activo
 * @param {string|null} [opciones.vendedorEmail=null] Vendedor; por defecto, el primero activo
 * @param {string} [opciones.vendedorPassword='password'] Contraseña del vendedor
 * @param {string} [opciones.base=''] URL del servidor sin /api; vacío = el mismo origen
 * @param {(mensaje: string) => void} [opciones.avisar] Recibe cada paso para mostrarlo
 * @param {typeof fetch} [opciones.fetchFn=fetch]
 */
export async function ejecutarPrueba({
    email,
    password,
    peticiones = 20,
    productoId = null,
    vendedorEmail = null,
    vendedorPassword = 'password',
    base = '',
    avisar = () => {},
    fetchFn = globalThis.fetch.bind(globalThis),
}) {
    const api = crearApi(base, fetchFn);
    const tokens = [];

    try {
        avisar(`Iniciando sesión como ${email}...`);
        const admin = exigir(
            await api('POST', '/login', { cuerpo: { email, password, device_name: 'prueba-concurrencia' } }),
            200,
            'Login del administrador',
        ).token;
        tokens.push(admin);

        avisar('Buscando el producto y el cliente...');
        const producto = productoId
            ? exigir(await api('GET', `/productos/${productoId}`, { token: admin }), 200, 'Leer el producto').data
            : exigir(await api('GET', '/productos?activo=1&per_page=1', { token: admin }), 200, 'Listar productos').data[0];
        if (!producto) {
            throw new Error('No hay productos activos.');
        }
        if (!producto.activo) {
            throw new Error(`El producto ${producto.codigo} está inactivo: no se puede vender.`);
        }

        const cliente = exigir(await api('GET', '/clientes?activo=1&per_page=1', { token: admin }), 200, 'Listar clientes').data[0];
        if (!cliente) {
            throw new Error('No hay clientes activos.');
        }

        if (producto.stock !== 1) {
            avisar(`Ajustando el stock de ${producto.codigo} de ${producto.stock} a 1...`);
            exigir(await api('POST', '/movimientos-inventario', {
                token: admin,
                cuerpo: {
                    producto_id: producto.id,
                    tipo: 'ajuste',
                    cantidad: 1 - producto.stock,
                    motivo: 'Prueba de concurrencia: dejar una unidad',
                },
            }), 201, 'Ajuste de stock');
        }
        const stockAntes = exigir(await api('GET', `/productos/${producto.id}`, { token: admin }), 200, 'Leer el producto').data.stock;

        let correoVendedor = vendedorEmail;
        if (!correoVendedor) {
            const usuarios = exigir(await api('GET', '/users?per_page=100', { token: admin }), 200, 'Listar usuarios').data;
            correoVendedor = usuarios.find((u) => u.activo && u.roles.includes('vendedor'))?.email;
            if (!correoVendedor) {
                throw new Error('No hay vendedores activos.');
            }
        }

        avisar(`Iniciando sesión como el vendedor ${correoVendedor}...`);
        const vendedor = exigir(
            await api('POST', '/login', { cuerpo: { email: correoVendedor, password: vendedorPassword, device_name: 'prueba-concurrencia' } }),
            200,
            'Login del vendedor',
        ).token;
        tokens.push(vendedor);

        avisar(`Lanzando ${peticiones} ventas simultáneas de 1 unidad...`);
        const pedido = {
            cliente_id: cliente.id,
            forma_pago: 'efectivo',
            items: [{ producto_id: producto.id, cantidad: 1 }],
        };
        const reloj = () => globalThis.performance.now();
        const inicio = reloj();
        const ventas = await Promise.all(Array.from({ length: peticiones }, async (_, indice) => {
            const salida = reloj() - inicio;
            try {
                const respuesta = await api('POST', '/ventas', { token: vendedor, cuerpo: pedido });

                return { numero: indice + 1, status: respuesta.status, datos: respuesta.datos, salida, llegada: reloj() - inicio };
            } catch (error) {
                return { numero: indice + 1, status: 0, datos: { message: String(error) }, salida, llegada: reloj() - inicio };
            }
        }));
        const duracionTotal = reloj() - inicio;

        avisar('Consultando el stock y el kardex...');
        const stockDespues = exigir(await api('GET', `/productos/${producto.id}`, { token: admin }), 200, 'Leer el producto').data.stock;
        const ventasHoy = exigir(
            await api('GET', `/movimientos-inventario?producto_id=${producto.id}&tipo=venta&desde=${hoy()}&per_page=1`, { token: admin }),
            200,
            'Leer el kardex',
        ).meta.total;

        const porCodigo = {};
        for (const venta of ventas) {
            porCodigo[venta.status] = (porCodigo[venta.status] ?? 0) + 1;
        }
        const aceptadas = ventas.filter((v) => v.status === 201);

        return {
            producto: { id: producto.id, codigo: producto.codigo, nombre: producto.nombre },
            vendedor: correoVendedor,
            peticiones,
            stockAntes,
            stockDespues,
            ventasHoy,
            porCodigo,
            facturas: aceptadas.map((v) => v.datos.data.numero),
            ejemplo409: ventas.find((v) => v.status === 409)?.datos ?? null,
            ventas,
            duracionTotal,
            correcta: aceptadas.length === Math.min(stockAntes, peticiones) && stockDespues === stockAntes - aceptadas.length && ventas.every((v) => v.status === 201 || v.status === 409),
        };
    } finally {
        await Promise.all(tokens.map((token) => api('POST', '/logout', { token }).catch(() => null)));
    }
}
