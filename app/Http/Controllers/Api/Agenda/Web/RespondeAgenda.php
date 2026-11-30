<?php

namespace App\Http\Controllers\Api\Agenda\Web;

use App\Services\Agenda\CatalogoServicioServicio;
use App\Support\ApiResponse;
use Illuminate\Support\Facades\DB;

/**
 * Respuesta paginada y filtros comunes de las pantallas de Servicios y Agenda.
 */
trait RespondeAgenda
{
    private function respuestaPaginada(string $mensaje, $paginador, array $metaExtra = [])
    {
        return ApiResponse::exito($mensaje, $paginador->items(), array_merge([
            'pagina_actual' => $paginador->currentPage(),
            'por_pagina' => $paginador->perPage(),
            'total' => $paginador->total(),
            'ultima_pagina' => $paginador->lastPage(),
        ], $metaExtra));
    }

    private function metaFiltros(): array
    {
        return [
            'opciones_filtro' => [
                'nombre' => DB::table('servicios.categorias_servicio')->distinct()->orderBy('nombre')->pluck('nombre')->values(),
                'categoria' => DB::table('servicios.categorias_servicio')->distinct()->orderBy('nombre')->pluck('nombre')->values(),
                'servicio' => DB::table('servicios.servicios')->distinct()->orderBy('nombre')->pluck('nombre')->values(),
                'sede' => DB::table('institucional.sedes')->distinct()->orderBy('nombre')->pluck('nombre')->values(),
                'cliente' => DB::table('agenda.reservas_dia as r')
                    ->join('clientes.deportistas as d', 'd.id', '=', 'r.cliente_id')
                    ->leftJoin('seguridad.users as u', 'u.id', '=', 'd.usuario_id')
                    ->leftJoin('personas.personas as p', 'p.id', '=', 'd.persona_id')
                    ->selectRaw('DISTINCT COALESCE(p.nombre_completo, u.name, d.codigo_deportista) as nombre')
                    ->orderBy('nombre')
                    ->pluck('nombre')
                    ->values(),
                'entrenador' => DB::table('entrenamiento.entrenadores as e')->join('seguridad.users as u', 'u.id', '=', 'e.usuario_id')
                    ->where('e.estado', 'ACTIVO')->orderBy('u.name')
                    ->selectRaw("COALESCE(u.name, CONCAT_WS(' ', u.nombres, u.apellidos)) as nombre")->pluck('nombre')->push('Sin entrenador')->values(),
                'estado_reserva' => DB::table('configuracion.estados_catalogo')->where('entidad', 'RESERVA')->where('activo', true)->orderBy('orden')->pluck('valor_interno')->values(),
            ],
            'catalogos' => array_merge(app(CatalogoServicioServicio::class)->opcionesFiltro(), [
                'estados_reserva' => DB::table('configuracion.estados_catalogo')
                    ->where('entidad', 'RESERVA')
                    ->where('activo', true)
                    ->orderBy('orden')
                    ->get(['id', 'codigo', 'valor_interno', 'nombre', 'color', 'es_inicial', 'es_final']),
            ]),
        ];
    }
}
