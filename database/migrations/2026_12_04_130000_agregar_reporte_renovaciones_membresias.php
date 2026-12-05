<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Reporte «Renovaciones de membresías» en el menú Reportes, para los mismos roles que
 * «Membresías por vencer». Queda justo después de ese reporte.
 */
return new class extends Migration
{
    private const CODIGO = 'REPORTES-MEMBRESIAS-RENOVACIONES';
    private const ACCION = '/reportes/renovaciones-membresias';
    private const NOMBRE = 'Renovaciones de membresías';

    private array $roles = ['SUPERADMINISTRADOR', 'ADMINISTRADOR', 'SUPERVISOR DE VENTAS'];

    private const ORDEN = [
        'REPORTES-MEMBRESIAS-POR-VENCER' => 8,
        self::CODIGO => 9,
        'REPORTES-CONCILIACION-CAJA' => 10,
        'REPORTES-PRODUCTOS-SERVICIOS' => 11,
    ];

    public function up(): void
    {
        $menuId = DB::table('seguridad.cpu_usermenu')->where('menu', 'Reportes')->value('id_usermenu');
        if (! $menuId) {
            return;
        }

        DB::table('seguridad.cpu_pagina_sistema')->updateOrInsert(
            ['id_menu' => self::CODIGO],
            ['clave_pagina' => 'RenovacionesMembresiasPage', 'created_at' => now(), 'updated_at' => now()]
        );

        $roles = DB::table('seguridad.cpu_userrole')->whereIn('role', $this->roles)->where('activo', true)->get(['id_userrole']);
        $datos = fn () => ['nombre' => self::NOMBRE, 'icono' => 'autorenew', 'activo' => true, 'orden' => self::ORDEN[self::CODIGO],
            'created_at' => now(), 'updated_at' => now()];

        foreach ($roles as $rol) {
            DB::table('seguridad.cpu_userrolefunction')->updateOrInsert(
                ['id_userrole' => $rol->id_userrole, 'id_usermenu' => $menuId, 'id_menu' => self::CODIGO, 'accion' => self::ACCION],
                $datos()
            );
            foreach (DB::table('seguridad.users')->where('usr_tipo', $rol->id_userrole)->get(['id']) as $usuario) {
                DB::table('seguridad.cpu_userfunction')->updateOrInsert(
                    ['id_users' => $usuario->id, 'id_userrole' => $rol->id_userrole, 'id_usermenu' => $menuId,
                        'id_menu' => self::CODIGO, 'accion' => self::ACCION],
                    $datos()
                );
            }
        }

        foreach (self::ORDEN as $menu => $orden) {
            foreach (['seguridad.cpu_userrolefunction', 'seguridad.cpu_userfunction'] as $tabla) {
                DB::table($tabla)->where('id_menu', $menu)->update(['orden' => $orden, 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        DB::table('seguridad.cpu_userfunction')->where('id_menu', self::CODIGO)->delete();
        DB::table('seguridad.cpu_userrolefunction')->where('id_menu', self::CODIGO)->delete();
        DB::table('seguridad.cpu_pagina_sistema')->where('id_menu', self::CODIGO)->delete();
    }
};
