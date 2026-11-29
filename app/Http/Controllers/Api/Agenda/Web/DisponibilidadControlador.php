<?php

namespace App\Http\Controllers\Api\Agenda\Web;

use App\Http\Controllers\Controller;
use App\Services\Agenda\DisponibilidadServicio;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

/**
 * Disponibilidad de entrenadores y servicios.
 */
class DisponibilidadControlador extends Controller
{
    public function __construct(
        private readonly DisponibilidadServicio $agenda,
    ) {
    }

    public function catalogos()
    {
        return ApiResponse::exito('Catálogos consultados.', $this->agenda->catalogos());
    }

    public function serviciosDisponibles(Request $request)
    {
        $datos = $request->validate([
            'entrenador_id' => 'required|integer|exists:pgsql.entrenamiento.entrenadores,id',
            'sede_id' => 'required|integer|exists:pgsql.institucional.sedes,id_sede',
        ]);

        return ApiResponse::exito(
            'Servicios disponibles consultados.',
            $this->agenda->serviciosDisponibles(
                (int) $datos['entrenador_id'],
                (int) $datos['sede_id'],
            ),
        );
    }

    public function disponibilidad(Request $request)
    {
        $datos = $request->validate([
            'sede_id' => 'required|integer|exists:pgsql.institucional.sedes,id_sede',
            'entrenador_id' => 'required|integer|exists:pgsql.entrenamiento.entrenadores,id',
            'servicio_id' => 'required|integer|exists:pgsql.servicios.servicios,id',
            'fecha' => 'required|date',
        ]);

        return ApiResponse::exito('Disponibilidad calculada.', $this->agenda->disponibilidad($datos));
    }
}
