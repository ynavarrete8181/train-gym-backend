<?php

namespace App\Http\Controllers\Api\Agenda\Web;

use App\Http\Controllers\Controller;
use App\Services\Agenda\ExcepcionHorarioServicio;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

/**
 * Excepciones de horario de entrenadores.
 */
class ExcepcionHorarioControlador extends Controller
{
    public function __construct(
        private readonly ExcepcionHorarioServicio $agenda,
    ) {
    }

    public function excepciones(Request $request)
    {
        $p = $this->agenda->listarExcepciones($request->all());

        return ApiResponse::exito('Excepciones consultadas.', $p->items(), [
            'pagina_actual' => $p->currentPage(),
            'por_pagina' => $p->perPage(),
            'total' => $p->total(),
            'ultima_pagina' => $p->lastPage(),
            'opciones_filtro' => $this->agenda->opcionesFiltro(),
        ]);
    }

    public function guardarExcepcion(Request $request, ?int $id = null)
    {
        $datos = $request->validate([
            'entrenador_id' => 'required|integer|exists:pgsql.entrenamiento.entrenadores,id',
            'sede_id' => 'required|integer|exists:pgsql.institucional.sedes,id_sede',
            'fecha_inicio' => 'required|date',
            'fecha_fin' => 'required|date|after_or_equal:fecha_inicio',
            'hora_inicio' => 'nullable|date_format:H:i',
            'hora_fin' => 'nullable|date_format:H:i|after:hora_inicio',
            'tipo' => 'required|string|in:NO_DISPONIBLE,HORARIO_ESPECIAL,CIERRE_SEDE,VACACIONES,CAPACITACION,OTRO',
            'motivo' => 'required|string|max:180',
            'observaciones' => 'nullable|string|max:1000',
            'activo' => 'boolean',
        ]);

        return ApiResponse::exito(
            'Excepción guardada correctamente.',
            (array) $this->agenda->guardarExcepcion($datos, $id),
            [],
            $id ? 200 : 201,
        );
    }
}
