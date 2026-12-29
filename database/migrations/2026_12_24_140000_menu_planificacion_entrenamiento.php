<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Menú «Planificación»: quien lo tiene ve a todos los deportistas, planifica y asigna
 * quién ejecuta. Queda disponible para el rol ENTRENADOR, pero no se entrega a nadie:
 * se concede persona por persona en Accesos (UsuarioService::PERMISOS_POR_PERSONA).
 */
return new class extends Migration
{
    private const MENU = 'ENTRENAMIENTO-PLANIFICACION';

    public function up(): void
    {
        DB::table('seguridad.cpu_pagina_sistema')->updateOrInsert(
            ['id_menu' => self::MENU],
            ['clave_pagina' => 'PlanificacionPage', 'created_at' => now(), 'updated_at' => now()]
        );

        $menu = DB::table('seguridad.cpu_usermenu')->where('menu', 'Entrenamiento')->value('id_usermenu');
        if (! $menu) {
            return;
        }
        $roles = DB::table('seguridad.cpu_userrole')->whereIn('role', ['ENTRENADOR', 'SUPERADMINISTRADOR'])->pluck('id_userrole');
        foreach ($roles as $rol) {
            DB::table('seguridad.cpu_userrolefunction')->updateOrInsert(['id_userrole' => $rol, 'id_menu' => self::MENU], [
                'id_usermenu' => $menu, 'nombre' => 'Planificación', 'accion' => '/planificacion', 'icono' => 'edit_calendar',
                'activo' => true, 'orden' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        foreach (['cpu_userfunction', 'cpu_userrolefunction', 'cpu_pagina_sistema'] as $tabla) {
            DB::table("seguridad.$tabla")->where('id_menu', self::MENU)->delete();
        }
    }
};
