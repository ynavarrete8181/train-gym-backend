<?php

namespace App\Http\Controllers\Api\Entrenamiento\Web;

use App\Http\Controllers\Controller;
use App\Services\Entrenamiento\PlanificacionServicio;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PlanificacionControlador extends Controller
{
    public function __construct(private readonly PlanificacionServicio $planificacion) {}

    public function deportistas(): JsonResponse
    {
        return ApiResponse::exito('Deportistas para planificar consultados.', $this->planificacion->deportistas(), [
            'entrenadores' => $this->planificacion->entrenadores(),
        ]);
    }

    public function asignarEntrenador(Request $request, int $id): JsonResponse
    {
        $datos = $request->validate([
            'entrenador_id' => ['present', 'nullable', 'integer', Rule::exists('pgsql.entrenamiento.entrenadores', 'id')->where('estado', 'ACTIVO')],
        ]);
        abort_unless(DB::table('clientes.deportistas')->where('id', $id)->exists(), 404);
        $entrenadorId = $datos['entrenador_id'] ? (int) $datos['entrenador_id'] : null;

        return ApiResponse::exito(
            $entrenadorId ? 'Entrenador asignado.' : 'El deportista quedó sin entrenador a cargo.',
            (array) $this->planificacion->asignarEntrenador($id, $entrenadorId)
        );
    }
}
