<?php

namespace App\Services\Entrenamiento;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Duplica cualquier rutina (modelo, plan personalizado o pretemporada) para no armarla de nuevo.
 * La copia es independiente: cambiarla no toca la original.
 */
class DuplicarPlanServicio
{
    public const DESTINOS = ['PIZARRA', 'MEMBRESIA', 'PERSONAL', 'PRETEMPORADA'];

    public function __construct(private readonly EntrenamientoServicio $entrenamiento, private readonly PretemporadaServicio $pretemporada) {}

    public function duplicar(int $origenId, array $datos): object
    {
        $origen = DB::table('entrenamiento.planes')->where('id', $origenId)->first();
        abort_unless($origen, 404, 'La rutina no existe.');
        if (! DB::table('entrenamiento.rutinas')->where('plan_id', $origenId)->exists()) {
            throw ValidationException::withMessages(['origen' => 'Esa rutina todavía no tiene ejercicios para copiar.']);
        }
        $nombre = trim($datos['nombre']);
        $inicio = $datos['fecha_inicio'];

        if ($datos['destino'] === 'PRETEMPORADA') {
            return $this->pretemporada->crear((int) $datos['cliente_id'], $inicio, $this->entrenamiento->finDeRutina($origenId, $inicio), $origenId, null, $nombre);
        }
        if ($datos['destino'] === 'PERSONAL') {
            return $this->entrenamiento->copiarPlan($origenId, [
                'cliente_id' => (int) $datos['cliente_id'], 'entrenador_id' => $datos['entrenador_id'] ?? null, 'nombre' => $nombre, 'fecha_inicio' => $inicio,
            ]);
        }
        if ($datos['destino'] === 'MEMBRESIA' && ! $origen->membresia_plan_id) {
            throw ValidationException::withMessages(['destino' => 'La rutina original no es de una membresía.']);
        }

        // La de una membresía nace en borrador (al activarla la ven sus miembros); la de
        // pizarra queda lista, porque no la ve nadie hasta que se publica.
        return $this->entrenamiento->copiarPlan($origenId, [
            'es_modelo' => true, 'cliente_id' => null, 'nombre' => $nombre, 'fecha_inicio' => $inicio, 'fecha_fin' => null, 'genero' => $origen->genero,
            'membresia_plan_id' => $datos['destino'] === 'MEMBRESIA' ? $origen->membresia_plan_id : null,
            'estado' => $datos['destino'] === 'MEMBRESIA' ? 'BORRADOR' : 'ACTIVO',
        ]);
    }
}
