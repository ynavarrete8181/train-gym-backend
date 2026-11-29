<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Submenú "Horarios de clases" en Servicios y Agenda: los turnos con cupo
 * (servicio + sede + día + hora + entrenador) que el cliente reserva en la app.
 * La pantalla (HorariosPage) ya existía pero no estaba en el menú.
 * Se da a los mismos roles que hoy ven "Jornadas" (GIMNASIO-HORARIOS).
 */
return new class extends Migration
{
    private const MENU = 'GIMNASIO-HORARIOS-CLASES';

    /** Orden del submenú Servicios y Agenda después de agregar el nuevo. */
    private const ORDEN = [
        'GIMNASIO-CATEGORIAS-SERVICIO' => 1,
        'GIMNASIO-SERVICIOS' => 2,
        'GIMNASIO-HORARIOS' => 3,
        self::MENU => 4,
        'GIMNASIO-DISPONIBILIDAD' => 5,
        'GIMNASIO-RESERVAS-DIA' => 6,
        'GIMNASIO-EXCEPCIONES-HORARIO' => 7,
    ];

    public function up(): void
    {
        $jornadas = DB::table('seguridad.cpu_userrolefunction')->where('id_menu', 'GIMNASIO-HORARIOS')->get();
        if ($jornadas->isEmpty()) {
            return;
        }

        DB::table('seguridad.cpu_pagina_sistema')->updateOrInsert(
            ['id_menu' => self::MENU],
            ['clave_pagina' => 'HorariosPage', 'created_at' => now(), 'updated_at' => now()]
        );

        foreach ($jornadas as $base) {
            $funcion = [
                'id_usermenu' => $base->id_usermenu,
                'nombre' => 'Horarios de clases',
                'accion' => '/horarios-clases',
                'icono' => 'calendar_month',
                'activo' => (bool) $base->activo,
                'orden' => self::ORDEN[self::MENU],
                'created_at' => now(),
                'updated_at' => now(),
            ];
            DB::table('seguridad.cpu_userrolefunction')->updateOrInsert(
                ['id_userrole' => $base->id_userrole, 'id_menu' => self::MENU], $funcion);

            // Usuarios que ya tienen Jornadas reciben también el nuevo submenú.
            $usuarios = DB::table('seguridad.cpu_userfunction')->where('id_menu', 'GIMNASIO-HORARIOS')
                ->where('id_userrole', $base->id_userrole)->pluck('id_users');
            foreach ($usuarios as $usuarioId) {
                DB::table('seguridad.cpu_userfunction')->updateOrInsert(
                    ['id_users' => $usuarioId, 'id_menu' => self::MENU], $funcion + ['id_userrole' => $base->id_userrole]);
            }
        }

        foreach (self::ORDEN as $menu => $orden) {
            DB::table('seguridad.cpu_userrolefunction')->where('id_menu', $menu)->update(['orden' => $orden]);
            DB::table('seguridad.cpu_userfunction')->where('id_menu', $menu)->update(['orden' => $orden]);
        }
    }

    public function down(): void
    {
        DB::table('seguridad.cpu_userfunction')->where('id_menu', self::MENU)->delete();
        DB::table('seguridad.cpu_userrolefunction')->where('id_menu', self::MENU)->delete();
        DB::table('seguridad.cpu_pagina_sistema')->where('id_menu', self::MENU)->delete();
    }
};
