<?php

namespace App\Services\Entrenamiento;

use App\Services\Concerns\RegistraAuditoria;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Qué rutinas modelo están en la pizarra de una sede (Híbrido, Deportivo General…).
 * Las decide quien planifica y se ven en la TV y en la app hasta que las cambie;
 * cada una avanza sola de día y de semana.
 */
class PizarraPublicadaServicio
{
    use RegistraAuditoria;

    /** Solo las activas y con ejercicios, con la semana en que va el grupo. */
    public function deSede(int $sedeId): Collection
    {
        $hoy = now('America/Guayaquil')->toDateString();

        return DB::table('entrenamiento.pizarra_rutinas as pr')
            ->join('entrenamiento.planes as p', 'p.id', '=', 'pr.plan_id')
            ->leftJoin('membresias.planes as mp', 'mp.id', '=', 'p.membresia_plan_id')
            ->where('pr.sede_id', $sedeId)->where('p.es_modelo', true)->where('p.estado', 'ACTIVO')
            ->orderBy('pr.orden')
            ->get(['p.id', 'p.nombre', 'p.objetivo', 'p.sistema', 'p.genero', 'p.fecha_inicio', 'p.fecha_fin', 'mp.nombre as membresia_plan_nombre',
                DB::raw('(SELECT MAX(r.semana) FROM entrenamiento.rutinas r WHERE r.plan_id = p.id) as total_semanas')])
            ->filter(fn (object $p): bool => (int) $p->total_semanas > 0)
            ->map(function (object $p) use ($hoy): object {
                $p->total_semanas = (int) $p->total_semanas;
                $p->semana_en_curso = EntrenamientoServicio::semanaDelGrupo($p->fecha_inicio, $p->total_semanas, $hoy);

                return $p;
            })->values();
    }

    /** Reemplaza lo publicado en la sede; sin rutinas, la pizarra queda vacía. */
    public function publicar(int $sedeId, array $planIds, int $usuarioId): Collection
    {
        $validos = DB::table('entrenamiento.planes as p')->whereIn('p.id', $planIds)->where('p.es_modelo', true)->where('p.estado', 'ACTIVO')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('entrenamiento.rutinas as r')->whereColumn('r.plan_id', 'p.id'))->count();
        if ($validos !== count($planIds)) {
            throw ValidationException::withMessages(['plan_ids' => 'Solo se publican rutinas modelo activas y con ejercicios.']);
        }

        DB::transaction(function () use ($sedeId, $planIds, $usuarioId): void {
            $antes = DB::table('entrenamiento.pizarra_rutinas')->where('sede_id', $sedeId)->orderBy('orden')->pluck('plan_id')->all();
            DB::table('entrenamiento.pizarra_rutinas')->where('sede_id', $sedeId)->delete();
            foreach (array_values($planIds) as $i => $planId) {
                DB::table('entrenamiento.pizarra_rutinas')->insert([
                    'sede_id' => $sedeId, 'plan_id' => $planId, 'orden' => $i + 1, 'publicado_por' => $usuarioId,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $this->auditar('entrenamiento', 'ACTUALIZAR', 'entrenamiento.pizarra_rutinas', $sedeId, ['plan_ids' => $antes], ['plan_ids' => array_values($planIds)]);
        });

        return $this->deSede($sedeId);
    }

    /**
     * Lo que puede ver un deportista: la pizarra de la sede donde tiene pase o membresía hoy,
     * sin las rutinas del otro sexo (Híbrido tiene una para hombres y otra para mujeres).
     */
    public function paraDeportista(int $deportistaId): Collection
    {
        $sedeId = $this->sedeDeHoy($deportistaId);
        if (! $sedeId) {
            return collect();
        }
        $genero = DB::table('clientes.deportistas as d')->leftJoin('personas.personas as p', 'p.id', '=', 'd.persona_id')
            ->where('d.id', $deportistaId)->value(DB::raw('COALESCE(p.genero, d.genero)'));

        return $this->deSede($sedeId)
            ->filter(fn (object $p): bool => ! $p->genero || ! in_array($genero, ['FEMENINO', 'MASCULINO'], true) || $p->genero === $genero)
            ->values();
    }

    /** Nombre de la pizarra escrita a mano para hoy en su sede, si la hay. */
    public function escritaHoy(int $deportistaId): ?string
    {
        $sedeId = $this->sedeDeHoy($deportistaId);

        return $sedeId ? DB::table('entrenamiento.pizarras_generales')->where('sede_id', $sedeId)
            ->whereDate('fecha', now('America/Guayaquil')->toDateString())->value('nombre') : null;
    }

    /** Misma regla que la pizarra del día: el pase o la membresía vigente que empezó más tarde. */
    private function sedeDeHoy(int $deportistaId): ?int
    {
        $hoy = now('America/Guayaquil')->toDateString();
        $sede = DB::table('membresias.membresias')->where('deportista_id', $deportistaId)->where('estado', 'ACTIVA')
            ->whereDate('fecha_inicio', '<=', $hoy)->whereDate('fecha_fin', '>=', $hoy)
            ->orderByDesc('fecha_inicio')->value('sede_id');

        return $sede ? (int) $sede : null;
    }
}
