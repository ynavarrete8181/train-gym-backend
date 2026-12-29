<?php

namespace App\Http\Controllers\Api\Entrenamiento\Web;

use App\Http\Controllers\Controller;
use App\Services\Entrenamiento\PlanificacionServicio;
use App\Services\Entrenamiento\PretemporadaServicio;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PlanificacionControlador extends Controller
{
    public function __construct(private readonly PlanificacionServicio $planificacion, private readonly PretemporadaServicio $pretemporada) {}

    public function deportistas(): JsonResponse
    {
        return ApiResponse::exito('Deportistas para planificar consultados.', $this->planificacion->deportistas(), [
            'entrenadores' => $this->planificacion->entrenadores(),
            'sistemas' => config('entrenamiento.sistemas'),
        ]);
    }

    public function crearPretemporada(Request $request, int $id): JsonResponse
    {
        abort_unless(DB::table('clientes.deportistas')->where('id', $id)->exists(), 404);
        $datos = $request->validate([
            'fecha_inicio' => 'required|date_format:Y-m-d',
            'fecha_fin' => 'required|date_format:Y-m-d|after_or_equal:fecha_inicio|after_or_equal:'.now('America/Guayaquil')->toDateString(),
            'modelo_id' => ['nullable', 'integer', Rule::exists('pgsql.entrenamiento.planes', 'id')->where('es_modelo', true)],
            'sistema' => ['nullable', 'required_without:modelo_id', Rule::in(config('entrenamiento.sistemas'))],
        ], [
            'fecha_fin.after_or_equal' => 'La pretemporada debe terminar después de su inicio y no puede estar vencida.',
            'sistema.required_without' => 'Elige una rutina modelo o el sistema de entrenamiento.',
        ]);

        return ApiResponse::exito('Pretemporada creada.', (array) $this->pretemporada->crear(
            $id, $datos['fecha_inicio'], $datos['fecha_fin'], isset($datos['modelo_id']) ? (int) $datos['modelo_id'] : null, $datos['sistema'] ?? null
        ), [], 201);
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
