<?php

namespace App\Services\Entrenamiento;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pretemporada de un deportista: un plan propio con fechas que manda mientras dura.
 * No toca su plan anterior: al terminar vuelve solo a él o a la rutina de su membresía.
 */
class PretemporadaServicio
{
    public function __construct(private readonly EntrenamientoServicio $entrenamiento) {}

    public function crear(int $deportistaId, string $inicio, string $fin, ?int $origenId, ?string $sistema, ?string $nombre = null): object
    {
        return DB::transaction(function () use ($deportistaId, $inicio, $fin, $origenId, $sistema, $nombre): object {
            DB::table('clientes.deportistas')->where('id', $deportistaId)->lockForUpdate()->first();
            $choca = DB::table('entrenamiento.planes')->where('cliente_id', $deportistaId)
                ->where('es_pretemporada', true)->where('estado', 'ACTIVO')
                ->whereDate('fecha_inicio', '<=', $fin)->whereDate('fecha_fin', '>=', $inicio)->first(['fecha_inicio', 'fecha_fin']);
            if ($choca) {
                throw ValidationException::withMessages(['fecha_inicio' => "Ya tiene una pretemporada del {$choca->fecha_inicio} al {$choca->fecha_fin}."]);
            }

            $datos = ['fecha_fin' => $fin, 'es_pretemporada' => true];
            if ($origenId) {
                $nombre ??= 'Pretemporada · '.DB::table('entrenamiento.planes')->where('id', $origenId)->value('nombre');

                return $this->entrenamiento->copiarPlan($origenId, $datos + ['cliente_id' => $deportistaId, 'nombre' => $nombre, 'fecha_inicio' => $inicio]);
            }

            return $this->entrenamiento->guardarPlan($datos + [
                'cliente_id' => $deportistaId, 'nombre' => 'Pretemporada', 'sistema' => $sistema,
                'fecha_inicio' => $inicio, 'estado' => 'ACTIVO', 'es_modelo' => false,
            ]);
        });
    }
}
