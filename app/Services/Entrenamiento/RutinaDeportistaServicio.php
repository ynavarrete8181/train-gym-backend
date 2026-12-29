<?php

namespace App\Services\Entrenamiento;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Rutina de un día de un deportista, con sus kilos calculados: su plan propio o, si no
 * tiene, la rutina modelo de su membresía. También puede abrir las publicadas en la
 * pizarra de su sede. La misma para él (app) y para quien lo entrena.
 */
class RutinaDeportistaServicio
{
    public function __construct(private readonly EntrenamientoServicio $entrenamiento, private readonly PizarraPublicadaServicio $pizarra) {}

    public function consultar(int $deportistaId, ?int $semana = null, ?string $dia = null, ?int $planId = null): array
    {
        // Membresía vigente solo como dato informativo: el plan propio se ve aunque
        // hoy no tenga pase (la entrada al gimnasio la controla el pase/QR).
        $membresia = DB::table('membresias.membresias as m')
            ->join('membresias.planes as p', 'p.id', '=', 'm.plan_id')
            ->where('m.deportista_id', $deportistaId)
            ->where('m.estado', 'ACTIVA')
            ->whereDate('m.fecha_inicio', '<=', now('America/Guayaquil')->toDateString())
            ->whereDate('m.fecha_fin', '>=', now('America/Guayaquil')->toDateString())
            ->orderByRaw("CASE WHEN p.tipo_producto = 'MEMBRESIA' THEN 0 ELSE 1 END")
            ->orderByDesc('m.fecha_inicio')
            ->first(['m.id', 'm.plan_id', 'm.fecha_inicio', 'm.fecha_fin', 'p.nombre as membresia_nombre']);

        // El modelo de entrenamiento actual relaciona el plan con el deportista,
        // no directamente con la membresía. Se aplica la condición comercial
        // y se consulta SOLO el plan de entrenamiento activo de este deportista.
        $plan = DB::table('entrenamiento.planes as pl')
            ->where('pl.cliente_id', $deportistaId)
            ->tap(fn ($q) => EntrenamientoServicio::planVigente($q, now('America/Guayaquil')->toDateString()))
            ->first(['pl.id', 'pl.nombre', 'pl.objetivo', 'pl.fecha_inicio', 'pl.fecha_fin']);

        $entrenamiento = $this->entrenamiento;
        // Sin plan propio, el cliente ve la rutina modelo de su membresía y su sexo.
        $modelo = $plan ? null : $entrenamiento->modeloParaCliente($deportistaId);
        // La suya primero; además, lo que quien planifica tiene en la pizarra de su sede.
        $publicadas = $this->pizarra->paraDeportista($deportistaId);
        $opciones = $this->opciones($plan ?? $modelo, $publicadas, $this->pizarra->escritaHoy($deportistaId));
        $elegida = ($planId === null ? null : collect($opciones)->firstWhere('id', $planId)) ?? $opciones[0] ?? null;
        if (! $elegida || $elegida['tipo'] === 'DEL_DIA') {
            return ['opciones' => $opciones] + $this->vacio('SIN_PLAN_ENTRENAMIENTO', 'Todavía no tienes un plan de entrenamiento activo configurado.');
        }
        if ($elegida['tipo'] === 'PIZARRA') {
            $modelo = $publicadas->firstWhere('id', $elegida['id']);
        }

        if ($modelo) {
            $plan = $modelo;
            $totalSemanas = $modelo->total_semanas;
            $semanaEnCurso = $modelo->semana_en_curso;
        } else {
            $totalSemanas = max(1, (int) DB::table('entrenamiento.rutinas')->where('plan_id', $plan->id)->max('semana'));
            // Sin semana elegida, se abre la semana en curso según el inicio del plan.
            $semanaEnCurso = EntrenamientoServicio::semanaDelPlan($plan->fecha_inicio, now('America/Guayaquil')->toDateString());
        }
        $semana = (int) ($semana ?? min($totalSemanas, max(1, $semanaEnCurso)));
        $dia = $dia ?? mb_strtoupper(now('America/Guayaquil')->locale('es')->isoFormat('dddd'));
        $dia = strtr($dia, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U']);

        // Misma regla de "último RM" que la pizarra del entrenador.
        $ultimosRm = $entrenamiento->ultimosRmPorEjercicio($deportistaId);

        $diasConRutina = DB::table('entrenamiento.rutinas')->where('plan_id', $plan->id)->where('semana', $semana)
            ->selectRaw('DISTINCT UPPER(dia) as dia')->pluck('dia')->all();

        $ejercicios = DB::table('entrenamiento.rutinas as r')
            ->join('entrenamiento.ejercicios as e', 'e.id', '=', 'r.ejercicio_id')
            ->where('r.plan_id', $plan->id)
            ->where('r.semana', $semana)
            ->whereRaw('UPPER(r.dia) = ?', [$dia])
            ->where('e.activo', true)
            ->orderBy('r.orden')
            ->get([
                'r.id', 'r.semana', 'r.dia', 'r.bloque', 'r.orden', 'r.series',
                'r.repeticiones', 'r.carga_objetivo', 'r.tipo_carga',
                'r.descanso_segundos', 'r.notas',
                'e.id as ejercicio_id', 'e.nombre', 'e.grupo_muscular',
                'e.equipamiento', 'e.instrucciones', 'e.url_recurso', 'e.video_path',
            ])->map(function ($r) use ($ultimosRm, $entrenamiento): array {
                $rm = $ultimosRm->get($r->ejercicio_id);
                $porcentaje = $r->tipo_carga === 'PORCENTAJE_RM' ? (float) $r->carga_objetivo : null;
                // Misma regla que la pizarra y el RM temporal (series detalladas o armadas desde la rutina).
                $seriesPlanificadas = $entrenamiento->seriesParaApp($r, $rm ? (float) $rm->rm_estimado : null, $rm ? EvolucionRmServicio::origen($rm) : null);
                $transferencias = DB::table('entrenamiento.rutina_transferencias as t')
                    ->join('entrenamiento.ejercicios as e', 'e.id', '=', 't.ejercicio_id')
                    ->where('t.rutina_id', $r->id)->orderBy('t.orden')
                    ->get(['t.id', 't.orden', 't.modo_aplicacion', 't.observaciones', 'e.id as ejercicio_id', 'e.nombre', 'e.url_recurso', 'e.video_path'])
                    ->map(fn ($t): array => [
                        'id' => (int) $t->id, 'orden' => (int) $t->orden,
                        'ejercicio_id' => (int) $t->ejercicio_id, 'nombre' => $t->nombre,
                        'modo_aplicacion' => $t->modo_aplicacion, 'observaciones' => $t->observaciones,
                        'video_url' => $t->video_path ? Storage::disk('public')->url($t->video_path) : $t->url_recurso,
                        'series' => DB::table('entrenamiento.rutina_transferencia_series')->where('transferencia_id', $t->id)
                            ->orderBy('numero_serie')->get(['numero_serie', 'repeticiones', 'tiempo_segundos', 'distancia_metros', 'observaciones']),
                    ])->values();

                return [
                    'id' => $r->id,
                    'ejercicio_id' => $r->ejercicio_id,
                    'nombre' => $r->nombre,
                    'grupo_muscular' => $r->grupo_muscular,
                    'equipamiento' => $r->equipamiento,
                    'instrucciones' => $r->instrucciones,
                    'bloque' => $r->bloque,
                    'orden' => (int) $r->orden,
                    'series' => (int) $r->series,
                    'repeticiones' => $r->repeticiones,
                    'carga_objetivo' => $r->carga_objetivo,
                    'tipo_carga' => $r->tipo_carga,
                    'rm_estimado' => $rm ? (float) $rm->rm_estimado : null,
                    'rm_fecha' => $rm?->fecha_registro,
                    // Misma carga que la primera serie (redondeada a discos si es con barra).
                    'peso_sugerido' => $rm && $porcentaje !== null ? ($seriesPlanificadas[0]['target_load'] ?? null) : null,
                    'peso_sugerido_lb' => $rm && $porcentaje !== null ? ($seriesPlanificadas[0]['prescripcion_carga']['carga_libras'] ?? null) : null,
                    'series_planificadas' => $seriesPlanificadas,
                    'transferencias' => $transferencias,
                    'descanso_segundos' => $r->descanso_segundos,
                    'notas' => $r->notas,
                    'video_url' => $r->video_path
                        ? Storage::disk('public')->url($r->video_path)
                        : $r->url_recurso,
                ];
            })->values();

        return [
            'estado' => 'DISPONIBLE',
            'opciones' => $opciones,
            'membresia' => $membresia ? [
                'id' => $membresia->id,
                'nombre' => $membresia->membresia_nombre,
                'fecha_fin' => $membresia->fecha_fin,
            ] : null,
            'plan' => [
                'id' => $plan->id,
                'nombre' => $plan->nombre,
                'objetivo' => $plan->objetivo,
                'es_modelo' => (bool) $modelo,
                'en_pizarra' => $elegida['tipo'] === 'PIZARRA',
            ],
            'semana' => $semana,
            'dia' => $dia,
            'total_semanas' => $totalSemanas,
            'semana_en_curso' => min($totalSemanas, max(1, $semanaEnCurso)),
            'dias_con_rutina' => $diasConRutina,
            'ejercicios' => $ejercicios,
        ];
    }

    /** Rutinas que puede abrir: la suya, la escrita a mano para hoy (id 0) y las publicadas en la pizarra. */
    private function opciones(?object $propia, Collection $publicadas, ?string $escritaHoy): array
    {
        return [
            ...($propia ? [['id' => (int) $propia->id, 'nombre' => $propia->nombre, 'tipo' => 'PROPIA']] : []),
            ...($escritaHoy ? [['id' => 0, 'nombre' => $escritaHoy, 'tipo' => 'DEL_DIA']] : []),
            ...$publicadas->reject(fn (object $p): bool => (int) $p->id === (int) ($propia->id ?? 0))
                ->map(fn (object $p): array => ['id' => (int) $p->id, 'nombre' => $p->nombre, 'tipo' => 'PIZARRA'])->all(),
        ];
    }

    public function vacio(string $estado, string $mensaje): array
    {
        return [
            'estado' => $estado,
            'mensaje' => $mensaje,
            'membresia' => null,
            'plan' => null,
            'semana' => 1,
            'total_semanas' => 1,
            'ejercicios' => [],
        ];
    }
}
