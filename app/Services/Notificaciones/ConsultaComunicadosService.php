<?php

namespace App\Services\Notificaciones;

use Illuminate\Support\Facades\DB;

/**
 * Consultas de Comunicados e Historial (menú Notificaciones de la web).
 * Las operaciones de envío viven en CampaniaNotificacionService.
 */
class ConsultaComunicadosService
{
    public function listarCampanias(?string $estado, bool $historial, int $porPagina)
    {
        return DB::table('notificaciones.campanias as c')->leftJoin('notificaciones.plantillas as p', 'p.id', '=', 'c.plantilla_id')
            ->select('c.*', 'p.nombre as plantilla_nombre')
            ->when($estado === 'EN_PROCESO', fn ($x) => $x->whereIn('c.estado', ['EN_COLA', 'PROCESANDO']))
            ->when($estado === 'COMPLETADAS', fn ($x) => $x->whereIn('c.estado', ['COMPLETADA', 'COMPLETADA_CON_ERRORES']))
            ->when($estado === 'CON_ERRORES', fn ($x) => $x->whereIn('c.estado', ['ERROR', 'COMPLETADA_CON_ERRORES']))
            ->when($estado && ! in_array($estado, ['EN_PROCESO', 'COMPLETADAS', 'CON_ERRORES'], true), fn ($x) => $x->where('c.estado', $estado))
            ->when($historial, fn ($x) => $x->whereIn('c.estado', ['COMPLETADA', 'COMPLETADA_CON_ERRORES']))
            ->orderByDesc('c.id')->paginate($porPagina);
    }

    public function historialGeneral(?string $tipo, ?string $estado, int $porPagina)
    {
        $accesos = DB::table('notificaciones.notificaciones as n')
            ->leftJoin('seguridad.users as u', 'u.id', '=', 'n.usuario_id')
            ->selectRaw("n.id, 'ACCESO' as categoria, CASE WHEN n.tipo = 'RESTABLECIMIENTO_CLAVE' THEN 'Restablecimiento de contraseña' ELSE 'Invitación de acceso' END as titulo, COALESCE(u.name, n.correo_destino) as destinatario, n.correo_destino, n.estado, CASE WHEN n.estado = 'ENVIADA' THEN 1 ELSE 0 END as enviados, CASE WHEN n.estado = 'ERROR' THEN 1 ELSE 0 END as errores, COALESCE(n.enviado_at, n.encolado_at, n.created_at) as fecha");

        $comunicados = DB::table('notificaciones.campanias as c')
            ->selectRaw("c.id, 'COMUNICADO' as categoria, c.nombre as titulo, CONCAT(c.total_destinatarios, ' destinatario(s)') as destinatario, NULL as correo_destino, c.estado, c.total_enviados as enviados, c.total_errores as errores, COALESCE(c.finalizada_at, c.iniciada_at, c.created_at) as fecha");

        return DB::query()->fromSub($accesos->unionAll($comunicados), 'historial')
            ->when($tipo, fn ($q, $valor) => $q->where('categoria', $valor))
            ->when($estado, fn ($q, $valor) => $q->where('estado', $valor))
            ->orderByDesc('fecha')
            ->paginate($porPagina);
    }

    public function detalleAcceso(int $id): ?array
    {
        $notificacion = DB::table('notificaciones.notificaciones as n')
            ->leftJoin('seguridad.users as u', 'u.id', '=', 'n.usuario_id')
            ->leftJoin('notificaciones.plantillas as p', 'p.id', '=', 'n.plantilla_id')
            ->where('n.id', $id)
            ->selectRaw('n.*, u.name as usuario_nombre, u.cedula, p.nombre as plantilla_nombre, COALESCE(n.asunto_enviado, p.asunto) as asunto, COALESCE(n.cuerpo_html_enviado, p.cuerpo_html) as cuerpo_html, COALESCE(n.cuerpo_texto_enviado, p.cuerpo_texto) as cuerpo_texto')
            ->first();
        if (! $notificacion) {
            return null;
        }
        $intentos = DB::table('notificaciones.intentos')->where('notificacion_id', $id)->orderByDesc('numero_intento')->get();

        return compact('notificacion', 'intentos');
    }

    public function detalleComunicado(int $id): ?array
    {
        $campania = $this->campania($id);
        if (! $campania) {
            return null;
        }
        $destinatarios = $this->destinatarios($id);
        $intentos = DB::table('notificaciones.campania_intentos as i')
            ->join('notificaciones.campania_destinatarios as d', 'd.id', '=', 'i.destinatario_id')
            ->where('d.campania_id', $id)
            ->select('i.*', 'd.correo_destino', 'd.nombre_destinatario')
            ->orderByDesc('i.id')->get();

        return compact('campania', 'destinatarios', 'intentos');
    }

    public function notificacion(int $id): ?object
    {
        return DB::table('notificaciones.notificaciones')->find($id);
    }

    public function campania(int $id): ?object
    {
        return DB::table('notificaciones.campanias')->find($id);
    }

    public function destinatarios(int $campaniaId)
    {
        return DB::table('notificaciones.campania_destinatarios')->where('campania_id', $campaniaId)->orderBy('nombre_destinatario')->get();
    }

    public function eliminarBorrador(int $id): void
    {
        DB::transaction(function () use ($id): void {
            DB::table('notificaciones.campania_destinatarios')->where('campania_id', $id)->delete();
            DB::table('notificaciones.campanias')->where('id', $id)->delete();
        });
    }

    public function catalogos(): array
    {
        return [
            'plantillas' => DB::table('notificaciones.plantillas')->where('activo', true)->where('tipo', 'COMUNICADO')->orderBy('nombre')->get(),
            'usuarios' => DB::table('seguridad.users')->where('usr_estado', 1)->orderBy('name')->get(['id', 'name', 'email', 'cedula']),
            'usuarios_app' => DB::table('seguridad.usuarios_app as ua')
                ->join('seguridad.users as u', 'u.id', '=', 'ua.usuario_id')
                ->leftJoin('seguridad.usuario_app_vinculaciones as v', function ($join): void {
                    $join->on('v.usuario_app_id', '=', 'ua.id')->where('v.activo', true);
                })
                ->where('ua.activo', true)->where('u.usr_estado', 1)
                ->groupBy('u.id', 'u.name', 'u.email', 'u.cedula', 'ua.ultimo_acceso_at')
                ->orderBy('u.name')
                ->get(['u.id', 'u.name', 'u.email', 'u.cedula', 'ua.ultimo_acceso_at', DB::raw("STRING_AGG(v.tipo, ', ' ORDER BY v.tipo) as vinculaciones")]),
            'roles' => DB::table('seguridad.cpu_userrole')->where('activo', true)->orderBy('role')->get(['id_userrole as id', 'role as nombre']),
            'sedes' => DB::table('institucional.sedes')->where('activo', true)->orderBy('nombre')->get(['id_sede as id', 'nombre']),
            'unidades' => DB::table('institucional.unidades')->where('activo', true)->orderBy('nombre')->get(['id_unidad as id', 'nombre']),
            'carreras_areas' => DB::table('institucional.carreras_areas')->where('activo', true)->orderBy('nombre')->get(['id_carrera_area as id', 'nombre']),
        ];
    }
}
