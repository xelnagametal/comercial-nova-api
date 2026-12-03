<?php

namespace Database\Seeders;

use App\Enums\Rol;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Crea el administrador (admin@nova.com / admin123) y 20 vendedores (contraseña password).
 */
class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        User::factory()
            ->create([
                'name' => 'Administrador',
                'email' => 'admin@nova.com',
                'password' => Hash::make('admin123'),
            ])
            ->assignRole(Rol::Administrador->value);

        User::factory()
            ->count(20)
            ->create()
            ->each(fn (User $vendedor) => $vendedor->assignRole(Rol::Vendedor->value));
    }
}
