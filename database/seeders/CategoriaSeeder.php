<?php

namespace Database\Seeders;

use App\Models\Categoria;
use Illuminate\Database\Seeder;

class CategoriaSeeder extends Seeder
{
    /**
     * Categorías de una tienda de tecnología.
     */
    public function run(): void
    {
        $nombres = ['Laptops', 'Celulares', 'Tablets', 'Audio', 'Monitores', 'Impresoras', 'Accesorios'];

        foreach ($nombres as $nombre) {
            Categoria::factory()->create(['nombre' => $nombre]);
        }
    }
}
