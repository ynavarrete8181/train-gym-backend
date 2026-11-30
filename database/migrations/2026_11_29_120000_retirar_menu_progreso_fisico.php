<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Retira del menú "Entrenamiento → Progreso físico" (ENTRENAMIENTO-PROGRESO).
 * Apuntaba a una página que no existe en la web (ProgresoFichaCliente) y quedó
 * duplicado con Clientes → Progreso (Valoraciones), que es lo que ve el cliente
 * en la app. Solo se inactiva: la tabla, la ruta y el permiso se conservan.
 */
return new class extends Migration
{
    private const MENU = 'ENTRENAMIENTO-PROGRESO';

    public function up(): void
    {
        DB::table('seguridad.cpu_userrolefunction')->where('id_menu', self::MENU)->update(['activo' => false, 'updated_at' => now()]);
        DB::table('seguridad.cpu_userfunction')->where('id_menu', self::MENU)->update(['activo' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('seguridad.cpu_userrolefunction')->where('id_menu', self::MENU)->update(['activo' => true, 'updated_at' => now()]);
        DB::table('seguridad.cpu_userfunction')->where('id_menu', self::MENU)->update(['activo' => true, 'updated_at' => now()]);
    }
};
