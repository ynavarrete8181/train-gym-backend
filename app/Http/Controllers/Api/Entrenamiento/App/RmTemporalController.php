<?php

namespace App\Http\Controllers\Api\Entrenamiento\App;

use App\Http\Controllers\Controller;
use App\Services\Entrenamiento\EntrenamientoServicio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Simulación de cargas con un RM estimado por el propio deportista.
 * No persiste nada: el RM temporal solo recalcula la prescripción para la
 * pantalla actual. El RM oficial se sigue registrando desde administración.
 */
class RmTemporalController extends Controller
{
    public function calcular(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'plan_id' => 'required|integer',
            'plan_ejercicio_id' => 'required|integer',
            'rm_estimado' => 'required|numeric|min:1|max:2000',
            'semana' => 'nullable|integer|min:1|max:52',
            'dia' => 'nullable|string|max:20',
            'fecha_ejecucion' => 'nullable|date',
        ]);

        $rutina = $this->rutinaPropia($request, (int) $datos['plan_id'], (int) $datos['plan_ejercicio_id']);
        $rm = round((float) $datos['rm_estimado'], 2);

        return response()->json([
            'message' => 'Cargas calculadas con el RM estimado.',
            'rm_estimado_temporal' => $rm,
            'series' => $this->series($rutina, $rm, 'rm_temporal_app'),
        ]);
    }

    public function limpiar(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'plan_id' => 'required|integer',
            'plan_ejercicio_id' => 'required|integer',
            'semana' => 'nullable|integer|min:1|max:52',
            'dia' => 'nullable|string|max:20',
        ]);

        $rutina = $this->rutinaPropia($request, (int) $datos['plan_id'], (int) $datos['plan_ejercicio_id']);
        // Misma regla de "último RM" que la pizarra del entrenador y Mi rutina.
        $rm = app(EntrenamientoServicio::class)->ultimosRmPorEjercicio((int) $rutina->cliente_id)->get($rutina->ejercicio_id)?->rm_estimado;

        return response()->json([
            'message' => 'Se restableció el RM registrado.',
            'rm_estimado_temporal' => null,
            'series' => $this->series($rutina, $rm !== null ? (float) $rm : null, $rm !== null ? 'ultimo_rm_usuario' : null),
        ]);
    }

    private function rutinaPropia(Request $request, int $planId, int $rutinaId): object
    {
        $deportistaId = DB::table('clientes.deportistas')->where('usuario_id', $request->user()->id)->value('id');
        abort_unless($deportistaId, 403, 'La cuenta no tiene un deportista vinculado.');

        $rutina = DB::table('entrenamiento.rutinas as r')
            ->join('entrenamiento.planes as p', 'p.id', '=', 'r.plan_id')
            ->where('r.id', $rutinaId)
            ->where('r.plan_id', $planId)
            ->whereIn('p.id', app(EntrenamientoServicio::class)->planesVisiblesDelCliente((int) $deportistaId))
            ->first(['r.*', DB::raw((int) $deportistaId.' as cliente_id')]);
        abort_unless($rutina, 404, 'La prescripción no pertenece a tu plan.');

        return $rutina;
    }

    /**
     * Mismo formato que series_planificadas de GET /api/app/rutinas.
     */
    private function series(object $rutina, ?float $rm, ?string $origen): array
    {
        return app(EntrenamientoServicio::class)->seriesParaApp($rutina, $rm, $origen);
    }
}
