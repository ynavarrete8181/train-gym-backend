<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * El menú Entrenamiento sigue el orden de trabajo: primero lo que se prepara para el grupo,
 * luego lo de cada persona y al final el día a día. Solo cambia el orden, no los permisos.
 */
return new class extends Migration
{
    /** id_menu => [orden nuevo, orden anterior] */
    private const ORDEN = [
        'ENTRENAMIENTO-EJERCICIOS' => [1, 1],
        'ENTRENAMIENTO-RUTINAS' => [2, 3],
        'ENTRENAMIENTO-SESIONES' => [3, 6],
        'ENTRENAMIENTO-PLANIFICACION' => [4, 0],
        'ENTRENAMIENTO-PLANES' => [5, 2],
        'ENTRENAMIENTO-RM' => [6, 4],
        'ENTRENAMIENTO-EVALUACIONES' => [7, 5],
        'ENTRENADOR-MIS-DEPORTISTAS' => [8, 1],
        'ENTRENADOR-MI-AGENDA' => [9, 2],
    ];

    public function up(): void
    {
        $this->ordenar(0);
    }

    public function down(): void
    {
        $this->ordenar(1);
    }

    private function ordenar(int $posicion): void
    {
        $menu = DB::table('seguridad.cpu_usermenu')->where('menu', 'Entrenamiento')->value('id_usermenu');
        if (! $menu) {
            return;
        }
        // La plantilla del rol y lo que cada usuario ya tiene asignado.
        foreach (['cpu_userrolefunction', 'cpu_userfunction'] as $tabla) {
            foreach (self::ORDEN as $idMenu => $orden) {
                DB::table("seguridad.$tabla")->where('id_usermenu', $menu)->where('id_menu', $idMenu)
                    ->update(['orden' => $orden[$posicion]]);
            }
        }
    }
};
