<?php

namespace Database\Seeders;

use App\Models\Categoria;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Database\Seeder;

class ProductoSeeder extends Seeder
{
    /**
     * Catálogo de tecnología: [código, nombre, precio sin IVA, stock inicial].
     * Algunos productos quedan con poco stock o agotados para mostrar las alertas.
     * Todos llevan IVA 15 %.
     *
     * @var array<string, list<array{0: string, 1: string, 2: float, 3: int}>>
     */
    private const CATALOGO = [
        'Laptops' => [
            ['LAP-001', 'Laptop Lenovo IdeaPad 3 15" Ryzen 5 8GB 512GB', 549.00, 12],
            ['LAP-002', 'Laptop HP 15 Intel Core i5 16GB 512GB', 689.00, 8],
            ['LAP-003', 'Laptop ASUS Vivobook 14 Core i3 8GB 256GB', 429.00, 15],
            ['LAP-004', 'Laptop Dell Inspiron 15 Core i7 16GB 1TB', 949.00, 4],
            ['LAP-005', 'MacBook Air 13" M2 8GB 256GB', 1149.00, 3],
            ['LAP-006', 'Laptop Acer Nitro V 15 Gamer RTX 4050', 1099.00, 0],
        ],
        'Celulares' => [
            ['CEL-001', 'Samsung Galaxy A15 128GB', 189.00, 25],
            ['CEL-002', 'Samsung Galaxy A55 256GB', 429.00, 10],
            ['CEL-003', 'Xiaomi Redmi Note 13 256GB', 239.00, 18],
            ['CEL-004', 'Motorola Moto G84 256GB', 259.00, 9],
            ['CEL-005', 'iPhone 15 128GB', 999.00, 2],
            ['CEL-006', 'Honor X8b 256GB', 279.00, 7],
        ],
        'Tablets' => [
            ['TAB-001', 'Samsung Galaxy Tab A9 64GB', 169.00, 14],
            ['TAB-002', 'iPad 10.ª generación 64GB', 449.00, 5],
            ['TAB-003', 'Lenovo Tab M10 Plus 128GB', 219.00, 6],
            ['TAB-004', 'Xiaomi Redmi Pad SE 128GB', 199.00, 2],
        ],
        'Audio' => [
            ['AUD-001', 'Audífonos JBL Tune 520BT Bluetooth', 49.00, 30],
            ['AUD-002', 'Audífonos Sony WH-1000XM5', 349.00, 4],
            ['AUD-003', 'Parlante JBL Flip 6', 119.00, 11],
            ['AUD-004', 'Apple AirPods (3.ª generación)', 179.00, 6],
            ['AUD-005', 'Audífonos Xiaomi Redmi Buds 5', 29.00, 40],
        ],
        'Monitores' => [
            ['MON-001', 'Monitor Samsung 24" Full HD', 129.00, 10],
            ['MON-002', 'Monitor LG 27" IPS Full HD', 179.00, 7],
            ['MON-003', 'Monitor Dell 24" P2422H', 219.00, 3],
        ],
        'Impresoras' => [
            ['IMP-001', 'Impresora Epson EcoTank L3250 multifunción', 219.00, 9],
            ['IMP-002', 'Impresora Canon PIXMA G3170 multifunción', 199.00, 6],
            ['IMP-003', 'Impresora HP Smart Tank 580', 189.00, 0],
        ],
        'Accesorios' => [
            ['ACC-001', 'Mouse inalámbrico Logitech M185', 15.00, 60],
            ['ACC-002', 'Teclado y mouse Logitech MK270', 32.00, 25],
            ['ACC-003', 'Cargador USB-C 25W Samsung', 22.00, 35],
            ['ACC-004', 'Cable USB-C a USB-C 1 m', 8.00, 80],
            ['ACC-005', 'Funda para laptop 15.6"', 18.00, 20],
            ['ACC-006', 'Memoria USB Kingston 64GB', 9.00, 50],
            ['ACC-007', 'Disco SSD externo Kingston 1TB', 89.00, 5],
            ['ACC-008', 'Webcam Logitech C920 Full HD', 69.00, 3],
        ],
    ];

    /**
     * Foto del producto como data URI (igual que la envía el frontend), leída de
     * database/seeders/fotos/{codigo}.webp. Si no existe, el producto queda sin foto.
     */
    private function foto(string $codigo): ?string
    {
        $ruta = __DIR__."/fotos/{$codigo}.webp";

        return is_file($ruta) ? 'data:image/webp;base64,'.base64_encode((string) file_get_contents($ruta)) : null;
    }

    /**
     * Crea los productos y registra su inventario inicial como movimiento de entrada.
     */
    public function run(): void
    {
        $responsable = User::query()->firstOrFail();

        foreach (self::CATALOGO as $nombreCategoria => $productos) {
            $categoria = Categoria::query()->where('nombre', $nombreCategoria)->firstOrFail();

            foreach ($productos as [$codigo, $nombre, $precio, $stock]) {
                $producto = Producto::factory()->for($categoria)->create([
                    'codigo' => $codigo,
                    'nombre' => $nombre,
                    'precio' => $precio,
                    'porcentaje_iva' => 15,
                    'stock' => $stock,
                    'imagen' => $this->foto($codigo),
                ]);

                if ($stock > 0) {
                    MovimientoInventario::factory()
                        ->for($producto)
                        ->for($responsable)
                        ->create([
                            'tipo' => 'entrada',
                            'cantidad' => $stock,
                            'stock_resultante' => $stock,
                            'motivo' => 'Inventario inicial',
                            'created_at' => now()->subMonths(4),
                        ]);
                }
            }
        }
    }
}
