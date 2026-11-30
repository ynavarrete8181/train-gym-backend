<?php

namespace App\Services\Clientes;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Valoraciones del cliente (Clientes → Progreso) compartidas por la web y la app.
 * Las medidas corporales oficiales son las de Valoraciones; también se incluyen
 * las del registro antiguo "Progreso físico" (entrenamiento.progresos_corporales)
 * para no perder información ya cargada.
 */
class ValoracionServicio
{
    /** Historial de una sección de la valoración (web). */
    public function historial(int $deportistaId, string $seccion, bool $incluirInactivos = false): Collection
    {
        return DB::table('clientes.valoracion_registros')
            ->where('deportista_id', $deportistaId)->where('seccion', $seccion)
            ->when(! $incluirInactivos, fn ($q) => $q->where('estado', 'ACTIVO'))
            ->orderByDesc('fecha_registro')->orderByDesc('id')->limit(150)->get()
            ->map(function ($registro) {
                $registro->datos = json_decode($registro->datos ?: '{}', true);

                return $registro;
            });
    }

    /**
     * Controles corporales del cliente en orden cronológico (más antiguo primero).
     * Cada control tiene: id, origen, fecha_registro, peso_kg, talla_cm, cintura_cm,
     * grasa_corporal_pct, masa_magra_kg, imc, indice_cintura_altura, objetivo, observaciones.
     */
    public function controlesCorporales(int $deportistaId): Collection
    {
        $objetivo = DB::table('clientes.valoracion_registros')
            ->where('deportista_id', $deportistaId)->where('seccion', 'objetivos')->where('estado', 'ACTIVO')
            ->orderByDesc('fecha_registro')->orderByDesc('id')->value('datos');
        $objetivo = $objetivo ? (json_decode($objetivo, true)['objetivo'] ?? null) : null;

        $valoraciones = DB::table('clientes.valoracion_mediciones as m')
            ->join('clientes.valoracion_registros as r', 'r.id', '=', 'm.registro_id')
            ->where('m.deportista_id', $deportistaId)
            ->where('r.estado', 'ACTIVO')
            ->get(['m.id', 'r.fecha_registro', 'r.titulo', 'r.datos', 'm.peso_kg', 'm.talla_cm', 'm.cintura_cm',
                'm.grasa_corporal_pct', 'm.masa_magra_kg', 'm.imc', 'm.indice_cintura_altura'])
            ->map(fn ($m) => (object) [
                'id' => 'V'.$m->id,
                'origen' => 'VALORACION',
                'fecha_registro' => substr((string) $m->fecha_registro, 0, 10),
                'peso_kg' => $m->peso_kg, 'talla_cm' => $m->talla_cm, 'cintura_cm' => $m->cintura_cm,
                'grasa_corporal_pct' => $m->grasa_corporal_pct, 'masa_magra_kg' => $m->masa_magra_kg,
                'imc' => $m->imc, 'indice_cintura_altura' => $m->indice_cintura_altura,
                'objetivo' => $objetivo,
                'observaciones' => (json_decode($m->datos ?: '{}', true)['observaciones'] ?? null) ?: $m->titulo,
            ]);

        $anteriores = DB::table('entrenamiento.progresos_corporales')->where('cliente_id', $deportistaId)->get()
            ->map(fn ($p) => (object) [
                'id' => 'P'.$p->id,
                'origen' => 'PROGRESO_FISICO',
                'fecha_registro' => substr((string) $p->fecha_registro, 0, 10),
                'peso_kg' => $p->peso_kg, 'talla_cm' => $p->talla_cm, 'cintura_cm' => $p->cintura_cm,
                'grasa_corporal_pct' => $p->grasa_corporal_pct, 'masa_magra_kg' => $p->masa_magra_kg,
                'imc' => $p->imc,
                'indice_cintura_altura' => $p->talla_cm ? round((float) $p->cintura_cm / (float) $p->talla_cm, 3) : null,
                'objetivo' => $p->objetivo, 'observaciones' => $p->observaciones,
            ]);

        return $valoraciones->concat($anteriores)->sortBy(fn ($c) => $c->fecha_registro.' '.$c->id)->values();
    }

    /** Fichas para la app (más reciente primero), con el mismo formato que antes. */
    public function fichasParaCliente(int $deportistaId): array
    {
        $evaluaciones = $this->controlesCorporales($deportistaId)->reverse()->values()->map(fn ($p) => [
            'id' => $p->id, 'fecha_ficha' => $p->fecha_registro, 'fecha_registro' => $p->fecha_registro,
            'peso_kg' => (float) $p->peso_kg, 'talla_cm' => (float) $p->talla_cm, 'cintura_cm' => (float) $p->cintura_cm,
            'grasa_corporal_pct' => (float) $p->grasa_corporal_pct, 'masa_magra_kg' => (float) $p->masa_magra_kg,
            'imc' => (float) $p->imc,
            'cintura_altura' => $p->indice_cintura_altura !== null ? (float) $p->indice_cintura_altura : null,
            'objetivo' => $p->objetivo, 'observaciones' => $p->observaciones, 'estado' => 'COMPLETADA',
            'origen' => $p->origen,
        ]);

        return ['ficha' => $evaluaciones->first(), 'evaluaciones' => $evaluaciones->all()];
    }
}
