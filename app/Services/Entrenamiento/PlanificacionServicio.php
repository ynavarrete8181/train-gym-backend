<?php

namespace App\Services\Entrenamiento;

use App\Services\Equipo\AsignacionEntrenadorClienteServicio;
use Illuminate\Support\Facades\DB;

/** Vista de quien planifica: todos los deportistas, su plan vigente y quién lo ejecuta. */
class PlanificacionServicio
{
    public function __construct(private readonly AsignacionEntrenadorClienteServicio $asignaciones) {}

    public function deportistas(?int $id = null): array
    {
        $hoy = now('America/Guayaquil')->toDateString();

        // Membresía y plan con las mismas reglas con que la app elige lo que ve el deportista.
        return DB::table('clientes.deportistas as d')
            ->leftJoin('personas.personas as p', 'p.id', '=', 'd.persona_id')
            ->leftJoin('seguridad.users as u', 'u.id', '=', 'd.usuario_id')
            ->leftJoinLateral(DB::table('membresias.membresias as m')
                ->join('membresias.planes as mp', 'mp.id', '=', 'm.plan_id')
                ->whereColumn('m.deportista_id', 'd.id')->where('m.estado', 'ACTIVA')
                ->whereDate('m.fecha_inicio', '<=', $hoy)->whereDate('m.fecha_fin', '>=', $hoy)
                ->orderByRaw("CASE WHEN mp.tipo_producto = 'MEMBRESIA' THEN 0 ELSE 1 END")->orderByDesc('m.fecha_inicio')
                ->limit(1)->select('mp.nombre', 'mp.requiere_entrenador', 'm.fecha_fin'), 'mem')
            ->leftJoinLateral(EntrenamientoServicio::planVigente(DB::table('entrenamiento.planes as pl')->whereColumn('pl.cliente_id', 'd.id'), $hoy)
                ->select('pl.id', 'pl.nombre', 'pl.sistema', 'pl.fecha_fin', 'pl.es_pretemporada'), 'plan')
            // Pretemporada en curso o la próxima, y el plan al que vuelve cuando termina.
            ->leftJoinLateral(DB::table('entrenamiento.planes as pt')
                ->whereColumn('pt.cliente_id', 'd.id')->where('pt.estado', 'ACTIVO')->where('pt.es_pretemporada', true)
                ->whereDate('pt.fecha_fin', '>=', $hoy)->orderBy('pt.fecha_inicio')
                ->limit(1)->select('pt.fecha_inicio', 'pt.fecha_fin'), 'pre')
            ->leftJoinLateral(EntrenamientoServicio::planVigente(DB::table('entrenamiento.planes as pl')->whereColumn('pl.cliente_id', 'd.id'), DB::raw('pre.fecha_fin + 1'))
                ->select('pl.nombre'), 'despues')
            ->leftJoinLateral(DB::table('entrenamiento.asignaciones_entrenador_cliente as a')
                ->join('entrenamiento.entrenadores as e', 'e.id', '=', 'a.entrenador_id')
                ->join('seguridad.users as ue', 'ue.id', '=', 'e.usuario_id')
                ->whereColumn('a.deportista_id', 'd.id')->where('a.estado', 'ACTIVO')
                ->orderByDesc('a.fecha_inicio')->orderByDesc('a.id')
                ->limit(1)->select('e.id', 'ue.name'), 'ent')
            ->where('d.estado', 'ACTIVO')
            ->when($id, fn ($q) => $q->where('d.id', $id))
            ->orderByRaw('CASE WHEN mem.nombre IS NULL THEN 1 ELSE 0 END')
            ->orderByRaw('COALESCE(p.nombre_completo, u.name, d.codigo_deportista)')
            ->get([
                'd.id', 'd.codigo_deportista',
                DB::raw('COALESCE(p.nombre_completo, u.name, d.codigo_deportista) as nombre'),
                DB::raw('COALESCE(p.genero, d.genero) as genero'),
                'mem.nombre as membresia', 'mem.fecha_fin as membresia_fin',
                DB::raw('COALESCE(mem.requiere_entrenador, false) as requiere_entrenador'),
                'plan.id as plan_id', 'plan.nombre as plan_nombre', 'plan.sistema', 'plan.fecha_fin as plan_fin',
                DB::raw('COALESCE(plan.es_pretemporada, false) as en_pretemporada'),
                'pre.fecha_inicio as pretemporada_inicio', 'pre.fecha_fin as pretemporada_fin', 'despues.nombre as pretemporada_despues',
                'ent.id as entrenador_id', 'ent.name as entrenador',
            ])->all();
    }

    public function entrenadores(): array
    {
        return DB::table('entrenamiento.entrenadores as e')->join('seguridad.users as u', 'u.id', '=', 'e.usuario_id')
            ->where('e.estado', 'ACTIVO')->orderBy('u.name')->get(['e.id', 'u.name as nombre'])->all();
    }

    /** Deja a un solo entrenador a cargo de ejecutar el plan, o a ninguno. */
    public function asignarEntrenador(int $deportistaId, ?int $entrenadorId): ?object
    {
        return DB::transaction(function () use ($deportistaId, $entrenadorId): ?object {
            DB::table('clientes.deportistas')->where('id', $deportistaId)->lockForUpdate()->first();
            $actuales = DB::table('entrenamiento.asignaciones_entrenador_cliente')
                ->where('deportista_id', $deportistaId)->where('estado', 'ACTIVO')->get(['id', 'entrenador_id']);

            // Si ya está a cargo se conserva su asignación, con el horario que tuviera.
            $yaACargo = $actuales->contains(fn ($a) => (int) $a->entrenador_id === $entrenadorId);
            foreach ($actuales->where('entrenador_id', '!=', $entrenadorId) as $asignacion) {
                $this->asignaciones->finalizar((int) $asignacion->id);
            }
            if ($entrenadorId && ! $yaACargo) {
                $this->asignaciones->asignar(['deportista_id' => $deportistaId, 'entrenador_id' => $entrenadorId]);
            }

            return $this->deportistas($deportistaId)[0] ?? null;
        });
    }
}
