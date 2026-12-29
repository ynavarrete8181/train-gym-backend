<?php

namespace App\Http\Controllers\Api\Entrenamiento\App;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MiActividadController extends Controller
{
    public function rms(Request $request): JsonResponse
    {
        $id = $this->deportistaId($request);
        $datos = $id ? DB::table('entrenamiento.rm_registros as rm')
            ->join('entrenamiento.ejercicios as e', 'e.id', '=', 'rm.ejercicio_id')
            ->where('rm.cliente_id', $id)->orderByDesc('rm.fecha_registro')->orderByDesc('rm.id')
            ->get(['rm.id', 'e.nombre as ejercicio', 'e.grupo_muscular', 'e.equipamiento', 'e.url_recurso', 'e.video_path', 'rm.tipo_registro', 'rm.peso', 'rm.repeticiones', 'rm.repeticiones as repeticiones_usadas', 'rm.rm_estimado', 'rm.fecha_registro', 'rm.observaciones'])
            ->map(function ($rm): array {
                $estimado = (float) $rm->rm_estimado;

                return array_merge((array) $rm, [
                    'rm_estimado' => $estimado,
                    'rm_estimado_lb' => round($estimado * 2.2046226218, 2),
                    'peso_lb' => $rm->peso !== null ? round((float) $rm->peso * 2.2046226218, 2) : null,
                    'cargas_porcentaje' => collect([50, 60, 70, 75, 80, 85, 90, 95, 100])->map(fn (int $porcentaje): array => [
                        'porcentaje' => $porcentaje,
                        'kg' => round($estimado * $porcentaje / 100, 2),
                        'lb' => round($estimado * $porcentaje / 100 * 2.2046226218, 2),
                    ])->all(),
                ]);
            })->values() : collect();

        return response()->json(['data' => $datos]);
    }

    public function progreso(Request $request): JsonResponse
    {
        $id = $this->deportistaId($request);
        if (! $id) {
            return response()->json(['totalWeeks' => 0, 'performance' => $this->performanceVacio()]);
        }
        $filtro = (string) $request->query('filter', 'todo');
        // Cuenta todo lo registrado (también sesiones en progreso), no solo las completadas.
        $sesiones = DB::table('entrenamiento.sesiones')->where('cliente_id', $id)->whereIn('estado', ['COMPLETADA', 'EN_PROGRESO']);
        if (preg_match('/^semana_(\d+)$/', $filtro, $m)) {
            $sesiones->where('semana', (int) $m[1]);
        }
        $ids = $sesiones->pluck('id');
        $filas = DB::table('entrenamiento.sesiones_ejercicios as se')
            ->join('entrenamiento.sesiones as s', 's.id', '=', 'se.sesion_id')
            ->join('entrenamiento.ejercicios as e', 'e.id', '=', 'se.ejercicio_id')
            ->leftJoin('entrenamiento.series_ejecutadas as serie', 'serie.sesion_ejercicio_id', '=', 'se.id')
            ->whereIn('se.sesion_id', $ids)
            ->select('s.semana', 's.dia', 'e.nombre', 'se.id', 'se.series_objetivo', 'se.repeticiones_objetivo', 'serie.numero_serie', 'serie.peso_kg', 'serie.repeticiones', 'serie.completada')
            ->orderBy('s.semana')->orderBy('se.id')->orderBy('serie.numero_serie')->get();
        $semanas = $filas->groupBy('semana')->map(function ($items, $semana): array {
            $ejercicios = $items->groupBy('id')->map(function ($series): array {
                $primera = $series->first();
                $repsPlan = (int) $primera->repeticiones_objetivo;
                $seriesPlan = (int) $primera->series_objetivo;
                $repsReales = (int) $series->where('completada', true)->sum('repeticiones');

                return ['id' => $primera->id, 'name' => $primera->nombre, 'day' => $primera->dia,
                    'plannedReps' => $seriesPlan * $repsPlan, 'actualReps' => $repsReales,
                    'compliance' => $seriesPlan * $repsPlan > 0 ? round($repsReales / ($seriesPlan * $repsPlan) * 100) : 0,
                    'plannedSeries' => collect(range(1, $seriesPlan))->map(fn ($n) => ['number' => $n, 'reps' => $repsPlan, 'load' => 0])->all(),
                    'actualSeries' => $series->where('completada', true)->map(fn ($s) => ['number' => $s->numero_serie, 'reps' => (int) $s->repeticiones, 'load' => (float) $s->peso_kg])->values()->all()];
            })->values();

            return ['label' => 'Semana '.$semana, 'plannedReps' => $ejercicios->sum('plannedReps'), 'actualReps' => $ejercicios->sum('actualReps'), 'exercises' => $ejercicios->all()];
        })->values();
        $series = DB::table('entrenamiento.series_ejecutadas as serie')->join('entrenamiento.sesiones_ejercicios as se', 'se.id', '=', 'serie.sesion_ejercicio_id')->whereIn('se.sesion_id', $ids)->where('serie.completada', true)->get(['serie.peso_kg', 'serie.repeticiones']);
        $totalReps = (int) $series->sum('repeticiones');
        $planned = (int) $semanas->sum('plannedReps');
        $performance = ['hasLoadData' => $series->where('peso_kg', '>', 0)->isNotEmpty(), 'totalReps' => $totalReps,
            'plannedReps' => $planned, 'repsCompliance' => $planned ? round($totalReps / $planned * 100) : 0,
            'averageLoad' => round((float) $series->avg('peso_kg'), 1), 'maxLoad' => (float) $series->max('peso_kg'),
            'totalVolume' => round((float) $series->sum(fn ($s) => (float) $s->peso_kg * (int) $s->repeticiones), 1),
            'volumeEvolution' => $semanas->map(fn ($s, $i) => ['label' => 'S'.($i + 1), 'value' => $s['actualReps']])->all(),
            'comparisonEvolution' => $semanas->all()];

        // Semanas reales del plan del cliente (antes fijo en 4).
        $totalSemanas = (int) DB::table('entrenamiento.rutinas as r')->join('entrenamiento.planes as p', 'p.id', '=', 'r.plan_id')
            ->where('p.cliente_id', $id)->where('p.estado', 'ACTIVO')->max('r.semana');
        // Sin plan propio: las semanas de la rutina modelo que le toca.
        $totalSemanas = $totalSemanas ?: (int) (app(\App\Services\Entrenamiento\EntrenamientoServicio::class)->modeloParaCliente((int) $id)?->total_semanas
            ?? app(\App\Services\Entrenamiento\PizarraPublicadaServicio::class)->paraDeportista((int) $id)->max('total_semanas') ?? 0);

        return response()->json(['totalWeeks' => max(1, $totalSemanas), 'performance' => $performance]);
    }

    private function deportistaId(Request $request): ?int
    {
        $id = DB::table('clientes.deportistas')->where('usuario_id', $request->user()->id)->value('id');

        return $id ? (int) $id : null;
    }

    private function performanceVacio(): array
    {
        return ['hasLoadData' => false, 'totalReps' => 0, 'plannedReps' => 0, 'repsCompliance' => 0, 'averageLoad' => 0, 'maxLoad' => 0, 'totalVolume' => 0, 'volumeEvolution' => [], 'comparisonEvolution' => []];
    }
}
