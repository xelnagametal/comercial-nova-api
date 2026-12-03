<?php

namespace Database\Seeders;

use App\Models\Cliente;
use Illuminate\Database\Seeder;

class ClienteSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Cliente genérico del SRI para ventas sin datos del comprador.
        Cliente::factory()->conRuc()->create([
            'identificacion' => '9999999999999',
            'nombre' => 'CONSUMIDOR FINAL',
            'email' => null,
            'telefono' => null,
            'direccion' => null,
        ]);

        Cliente::factory()->count(15)->create();
        Cliente::factory()->conRuc()->count(5)->create();
        Cliente::factory()->conPasaporte()->count(2)->create();
        Cliente::factory()->inactivo()->count(2)->create();
    }
}
