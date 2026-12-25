<?php

namespace App\Services\Entrenamiento;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** RM de un deportista por ejercicio: punto de partida, pruebas de fin de mes y su línea de progreso. */
class EvolucionRmServicio
{
    private const DIAS_MES = 28; // el mes de planificación son 4 semanas

    private const DIAS_PRUEBA = 7; // la prueba se toma en la última semana

    public function __construct(private readonly EntrenamientoServicio $entrenamiento) {}

    public function consultar(int $deportistaId): array
    {
        $registros = DB::table('entrenamiento.rm_registros')->where('cliente_id', $deportistaId)
            ->orderBy('fecha_registro')->orderBy('id')
            ->get(['ejercicio_id', 'tipo_registro', 'peso', 'repeticiones', 'rm_estimado', 'fecha_registro'])->groupBy('ejercicio_id');

        $ejercicios = DB::table('entrenamiento.ejercicios')
            ->where(fn ($q) => $q->where(fn ($m) => $m->where('mide_rm', true)->where('activo', true))->orWhereIn('id', $registros->keys()))
            ->orderBy('nombre')->get(['id', 'nombre', 'mide_rm', 'activo'])
            ->map(function (object $ejercicio) use ($registros): array {
                $puntos = $registros->get($ejercicio->id, collect())->map(fn (object $r): array => [
                    'fecha' => $r->fecha_registro, 'tipo' => $r->tipo_registro, 'rm' => (float) $r->rm_estimado,
                    'peso' => (float) $r->peso, 'repeticiones' => $r->repeticiones,
                ])->values();

                return [
                    'ejercicio_id' => (int) $ejercicio->id, 'nombre' => $ejercicio->nombre,
                    'se_mide' => $ejercicio->mide_rm && $ejercicio->activo,
                    'inicial' => $puntos->first()['rm'] ?? null, 'actual' => $puntos->last()['rm'] ?? null,
                    'puntos' => $puntos,
                ];
            });

        return ['ejercicios' => $ejercicios, 'prueba' => $this->pruebaDelMes($deportistaId)];
    }

    /** Guarda todas las marcas o ninguna. En una prueba, 1 repetición es directa y de 2 a 10 se estima. */
    public function guardar(int $deportistaId, bool $inicial, string $fecha, array $marcas, ?string $observaciones): array
    {
        DB::transaction(function () use ($deportistaId, $inicial, $fecha, $marcas, $observaciones): void {
            foreach ($marcas as $marca) {
                $repeticiones = (int) ($marca['repeticiones'] ?? 1);
                $this->entrenamiento->guardarRm([
                    'cliente_id' => $deportistaId, 'ejercicio_id' => (int) $marca['ejercicio_id'], 'peso' => (float) $marca['peso'],
                    'tipo_registro' => $inicial ? 'INICIAL' : ($repeticiones === 1 ? 'DIRECTO' : 'ESTIMADO'),
                    'repeticiones' => $inicial ? null : $repeticiones,
                    'fecha_registro' => $fecha, 'observaciones' => $observaciones,
                ]);
            }
        });

        return $this->consultar($deportistaId);
    }

    private function pruebaDelMes(int $deportistaId): ?array
    {
        $hoy = now('America/Guayaquil')->toDateString();
        $ultima = DB::table('entrenamiento.rm_registros')->where('cliente_id', $deportistaId)
            ->where('tipo_registro', '<>', 'INICIAL')->max('fecha_registro');

        $plan = EntrenamientoServicio::planVigente(DB::table('entrenamiento.planes as pl')->where('pl.cliente_id', $deportistaId), $hoy)
            ->first(['pl.fecha_inicio', 'pl.fecha_fin', 'pl.es_pretemporada']);
        if ($plan?->es_pretemporada) {
            return self::ventanaPretemporada($plan->fecha_fin, $hoy, $ultima);
        }

        // Pretemporada recién terminada sin su prueba: es lo primero que falta al volver.
        $terminada = DB::table('entrenamiento.planes')->where('cliente_id', $deportistaId)
            ->where('es_pretemporada', true)->where('estado', 'ACTIVO')->whereDate('fecha_fin', '<', $hoy)
            ->whereDate('fecha_fin', '>=', Carbon::parse($hoy)->subDays(self::DIAS_MES)->toDateString())->max('fecha_fin');
        $prueba = $terminada ? self::ventanaPretemporada($terminada, $hoy, $ultima) : null;
        if ($prueba && $prueba['estado'] === 'TOCA') {
            return $prueba;
        }

        return $plan ? self::ventanaPrueba($plan->fecha_inicio, $hoy, $ultima) : null;
    }

    /** Última semana del mes en curso del plan y si en ella toca, falta o ya se hizo la prueba. */
    public static function ventanaPrueba(string $inicioPlan, string $hoy, ?string $ultimaPrueba): array
    {
        $inicio = Carbon::parse($inicioPlan)->startOfDay();
        $mes = intdiv((int) $inicio->diffInDays(Carbon::parse($hoy)->startOfDay()), self::DIAS_MES) + 1;
        $hasta = $inicio->copy()->addDays($mes * self::DIAS_MES - 1)->toDateString();

        return ['mes' => $mes] + self::estadoPrueba($hasta, $hoy, $ultimaPrueba);
    }

    /** La pretemporada se mide una vez, en su última semana (sin mes). */
    public static function ventanaPretemporada(string $fin, string $hoy, ?string $ultimaPrueba): array
    {
        return ['mes' => null] + self::estadoPrueba($fin, $hoy, $ultimaPrueba);
    }

    private static function estadoPrueba(string $hasta, string $hoy, ?string $ultimaPrueba): array
    {
        $desde = Carbon::parse($hasta)->subDays(self::DIAS_PRUEBA - 1)->toDateString();

        return ['desde' => $desde, 'hasta' => $hasta, 'estado' => match (true) {
            $ultimaPrueba !== null && $ultimaPrueba >= $desde => 'HECHA',
            $hoy >= $desde => 'TOCA',
            default => 'FALTA',
        }];
    }
}
