<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Contadores de numeración (una fila por documento). Se bloquea la fila para obtener el
     * siguiente número, así dos ventas simultáneas nunca leen el mismo valor y no quedan huecos.
     *
     * El contador de facturas arranca en el último número ya emitido.
     */
    public function up(): void
    {
        Schema::create('secuenciales', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 50)->unique();
            $table->unsignedBigInteger('valor')->default(0);
            $table->timestamps();
        });

        $ultimoNumero = DB::table('facturas')->where('numero', 'like', '001-001-%')->max('numero');

        DB::table('secuenciales')->insert([
            'nombre' => 'facturas',
            'valor' => $ultimoNumero === null ? 0 : (int) substr($ultimoNumero, -9),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('secuenciales');
    }
};
