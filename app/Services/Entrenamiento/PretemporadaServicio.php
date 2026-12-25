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

    public function crear(int $deportistaId, string $inicio, string $fin, ?int $modeloId, ?string $sistema): object
    {
        return DB::transaction(function () use ($deportistaId, $inicio, $fin, $modeloId, $sistema): object {
            DB::table('clientes.deportistas')->where('id', $deportistaId)->lockForUpdate()->first();
            $choca = DB::table('entrenamiento.planes')->where('cliente_id', $deportistaId)
                ->where('es_pretemporada', true)->where('estado', 'ACTIVO')
                ->whereDate('fecha_inicio', '<=', $fin)->whereDate('fecha_fin', '>=', $inicio)->first(['fecha_inicio', 'fecha_fin']);
            if ($choca) {
                throw ValidationException::withMessages(['fecha_inicio' => "Ya tiene una pretemporada del {$choca->fecha_inicio} al {$choca->fecha_fin}."]);
            }

            $datos = ['fecha_fin' => $fin, 'es_pretemporada' => true];
            if ($modeloId) {
                return $this->entrenamiento->asignarModelo($modeloId, $deportistaId, $inicio, null, $datos, 'Pretemporada · ');
            }

            return $this->entrenamiento->guardarPlan($datos + [
                'cliente_id' => $deportistaId, 'nombre' => 'Pretemporada', 'sistema' => $sistema,
                'fecha_inicio' => $inicio, 'estado' => 'ACTIVO', 'es_modelo' => false,
            ]);
        });
    }
}
