<?php

namespace App\Http\Controllers\Api\Equipo\Web;

use App\Http\Controllers\Controller;
use App\Services\Entrenamiento\EntrenamientoServicio;
use App\Services\Entrenamiento\RutinaDeportistaServicio;
use App\Services\Equipo\AlcanceEntrenadorServicio;
use App\Services\Equipo\AsignacionEntrenadorClienteServicio;
use App\Services\Equipo\EntrenadorServicio;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MiTrabajoEntrenadorControlador extends Controller
{
    public function __construct(
        private readonly EntrenadorServicio $entrenadores,
        private readonly AsignacionEntrenadorClienteServicio $asignaciones,
    ) {}

    public function deportistas(Request $request): JsonResponse
    {
        $entrenador = $this->resolverEntrenador($request);

        return ApiResponse::exito(
            'Deportistas asignados consultados.',
            $this->asignaciones->listarPorEntrenador((int) $entrenador->id, 'ACTIVO'),
        );
    }

    /** Lo que debe dirigir quien ejecuta: solo lectura, con los mismos kilos que ve el deportista. */
    public function rutina(Request $request, int $id, RutinaDeportistaServicio $rutinas, AlcanceEntrenadorServicio $alcance): JsonResponse
    {
        $alcance->autorizar($request->user(), $id);
        $datos = $request->validate([
            'semana' => 'nullable|integer|min:1|max:52',
            'dia' => 'nullable|in:'.implode(',', EntrenamientoServicio::DIAS),
            'plan_id' => 'nullable|integer|min:0',
        ]);
        $rutina = $rutinas->consultar($id, isset($datos['semana']) ? (int) $datos['semana'] : null, $datos['dia'] ?? null,
            isset($datos['plan_id']) ? (int) $datos['plan_id'] : null);

        return ApiResponse::exito($rutina['mensaje'] ?? 'Rutina del deportista consultada.', $rutina);
    }

    public function agenda(Request $request): JsonResponse
    {
        $entrenador = $this->resolverEntrenador($request);

        return ApiResponse::exito(
            'Agenda del entrenador consultada.',
            $this->entrenadores->listarTurnos((int) $entrenador->id),
        );
    }

    private function resolverEntrenador(Request $request): object
    {
        $entrenador = $this->entrenadores->obtenerPorUsuario((int) $request->user()->id);

        abort_if(! $entrenador, 403, 'El usuario autenticado no tiene un perfil de entrenador activo.');

        return $entrenador;
    }
}
