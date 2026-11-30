<?php

namespace App\Services\Agenda;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Disponibilidad de entrenadores y servicios para una fecha.
 */
class DisponibilidadServicio
{
    private const DIAS = [
        1 => 'LUNES',
        2 => 'MARTES',
        3 => 'MIERCOLES',
        4 => 'JUEVES',
        5 => 'VIERNES',
        6 => 'SABADO',
        7 => 'DOMINGO',
    ];


    public function catalogos(): array
    {
        return [
            'sedes' => DB::table('institucional.sedes')
                ->where('activo', true)
                ->where('permite_reservas', true)
                ->orderBy('nombre')
                ->get(['id_sede as id', 'nombre']),
            'servicios' => DB::table('servicios.servicios')
                ->where('activo', true)
                ->where('requiere_reserva', true)
                ->orderBy('nombre')
                ->get(['id', 'nombre', 'duracion_minutos', 'capacidad_base']),
        ];
    }

    public function serviciosDisponibles(int $entrenadorId, int $sedeId): array
    {
        // El catálogo de servicios habilitados es independiente de la jornada.
        // La vigencia, sede y franjas se verifican al calcular la disponibilidad
        // para la fecha seleccionada, no al poblar este selector.
        return DB::table('entrenamiento.entrenador_servicios as es')
            ->join('servicios.servicios as s', 's.id', '=', 'es.servicio_id')
            ->where('es.entrenador_id', $entrenadorId)
            ->where('es.activo', true)
            ->where('s.activo', true)
            ->where('s.requiere_reserva', true)
            ->orderBy('s.nombre')
            ->get([
                's.id',
                's.nombre',
                's.duracion_minutos',
                's.capacidad_base',
            ])
            ->all();
    }

    public function disponibilidad(array $filtros): array
    {
        $fecha = Carbon::parse($filtros['fecha'])->startOfDay();
        $dia = self::DIAS[$fecha->isoWeekday()] ?? null;
        $entrenadorId = (int) $filtros['entrenador_id'];
        $sedeId = (int) $filtros['sede_id'];
        $servicioId = (int) $filtros['servicio_id'];

        $servicio = DB::table('servicios.servicios as s')
            ->join('entrenamiento.entrenador_servicios as es', function ($join) use ($entrenadorId): void {
                $join->on('es.servicio_id', '=', 's.id')
                    ->where('es.entrenador_id', $entrenadorId)
                    ->where('es.activo', true);
            })
            ->where('s.id', $servicioId)
            ->where('s.activo', true)
            ->where('s.requiere_reserva', true)
            ->first(['s.id', 's.nombre', 's.duracion_minutos', 's.capacidad_base']);

        if (! $servicio) {
            throw ValidationException::withMessages([
                'servicio_id' => 'El entrenador no tiene habilitado este servicio.',
            ]);
        }

        $franjas = DB::table('agenda.entrenador_horarios as h')
            ->join('agenda.entrenador_horario_franjas as f', 'f.entrenador_horario_id', '=', 'h.id')
            ->where('h.entrenador_id', $entrenadorId)
            ->where('h.activo', true)
            ->where('f.activo', true)
            ->where('f.sede_id', $sedeId)
            ->where('f.dia_semana', $dia)
            ->whereDate('h.fecha_inicio', '<=', $fecha->toDateString())
            ->where(function ($q) use ($fecha): void {
                $q->whereNull('h.fecha_fin')
                    ->orWhereDate('h.fecha_fin', '>=', $fecha->toDateString());
            })
            ->get(['h.id as horario_id', 'f.id as franja_id', 'f.hora_inicio', 'f.hora_fin']);

        $bloques = collect();

        // Clases (Horarios de clases) que el entrenador dicta ese día, en cualquier sede:
        // mientras dicta una clase no está libre para una sesión 1:1.
        $clases = DB::table('agenda.horarios_servicio as hs')
            ->join('servicios.servicios as sv', 'sv.id', '=', 'hs.servicio_id')
            ->join('institucional.sedes as sd', 'sd.id_sede', '=', 'hs.sede_id')
            ->where('hs.entrenador_id', $entrenadorId)
            ->where('hs.activo', true)
            ->whereNull('hs.deleted_at')
            ->where('hs.dia_semana', $dia)
            ->get(['hs.id', 'hs.hora_inicio', 'hs.hora_fin', 'sv.nombre as servicio', 'sd.nombre as sede']);
        $turnosDeClase = $clases->pluck('id')->all();

        foreach ($franjas as $franja) {
            $inicio = Carbon::parse($fecha->toDateString() . ' ' . $franja->hora_inicio);
            $finJornada = Carbon::parse($fecha->toDateString() . ' ' . $franja->hora_fin);
            $recesos = DB::table('agenda.entrenador_horario_recesos')
                ->where('entrenador_horario_id', $franja->horario_id)
                ->where('dia_semana', $dia)
                ->where('activo', true)
                ->get(['hora_inicio', 'hora_fin', 'descripcion', 'tipo']);
            $duracion = max(5, (int) $servicio->duracion_minutos);
            $capacidad = max(1, (int) $servicio->capacidad_base);

            while ($inicio->copy()->addMinutes($duracion)->lte($finJornada)) {
                $fin = $inicio->copy()->addMinutes($duracion);

                $estado = 'DISPONIBLE';
                $motivo = null;

                foreach ($recesos as $receso) {
                    if ($this->solapa(
                        $inicio->format('H:i:s'),
                        $fin->format('H:i:s'),
                        $receso->hora_inicio,
                        $receso->hora_fin
                    )) {
                        $estado = 'RECESO';
                        $motivo = $receso->descripcion ?: $receso->tipo;
                        break;
                    }
                }

                $excepcion = $this->buscarExcepcion(
                    $entrenadorId,
                    $sedeId,
                    $fecha->toDateString(),
                    $inicio->format('H:i:s'),
                    $fin->format('H:i:s'),
                );

                if ($excepcion) {
                    $estado = 'EXCEPCION';
                    $motivo = $excepcion->motivo;
                }

                if ($estado === 'DISPONIBLE') {
                    $clase = $clases->first(fn ($c) => $this->solapa($inicio->format('H:i:s'), $fin->format('H:i:s'), $c->hora_inicio, $c->hora_fin));
                    if ($clase) {
                        $estado = 'CLASE';
                        $motivo = 'Dicta '.$clase->servicio.' '.substr($clase->hora_inicio, 0, 5).'–'.substr($clase->hora_fin, 0, 5).' en '.$clase->sede;
                    }
                }

                // Sesiones con este entrenador (app o recepción), incluidas las ya atendidas;
                // las reservas de sus clases ya bloquean el horario arriba.
                $reservas = DB::table('agenda.reservas_dia')
                    ->where('entrenador_id', $entrenadorId)
                    ->where('sede_id', $sedeId)
                    ->whereDate('fecha', $fecha->toDateString())
                    ->whereIn('estado', ReservaServicio::ESTADOS_OCUPAN_CUPO)
                    ->where(fn ($q) => $q->whereNull('horario_id')->orWhereNotIn('horario_id', $turnosDeClase ?: [0]))
                    ->where('hora_inicio', '<', $fin->format('H:i:s'))
                    ->where('hora_fin', '>', $inicio->format('H:i:s'))
                    ->count();

                if ($estado === 'DISPONIBLE' && $reservas >= $capacidad) {
                    $estado = 'RESERVADO';
                    $motivo = 'Cupo completo';
                }

                $bloques->push([
                    'asignacion_id' => null,
                    'entrenador_horario_id' => $franja->horario_id,
                    'franja_id' => $franja->franja_id,
                    'jornada' => 'Horario personalizado',
                    'fecha' => $fecha->toDateString(),
                    'hora_inicio' => $inicio->format('H:i'),
                    'hora_fin' => $fin->format('H:i'),
                    'estado' => $estado,
                    'motivo' => $motivo,
                    'reservas' => $reservas,
                    'capacidad' => $capacidad,
                    'cupos_disponibles' => max(0, $capacidad - $reservas),
                ]);

                $inicio = $fin;
            }
        }

        return [
            'fecha' => $fecha->toDateString(),
            'dia' => $dia,
            'servicio' => $servicio,
            'slots' => $bloques
                ->unique(fn ($slot) => $slot['hora_inicio'] . '-' . $slot['hora_fin'])
                ->sortBy('hora_inicio')
                ->values()
                ->all(),
        ];
    }

    private function buscarExcepcion(
        int $entrenadorId,
        int $sedeId,
        string $fecha,
        string $horaInicio,
        string $horaFin
    ): ?object {
        return DB::table('agenda.excepciones_horario')
            ->where('entrenador_id', $entrenadorId)
            ->where('sede_id', $sedeId)
            ->where('activo', true)
            ->whereDate('fecha_inicio', '<=', $fecha)
            ->whereDate('fecha_fin', '>=', $fecha)
            ->where(function ($q) use ($horaInicio, $horaFin): void {
                $q->whereNull('hora_inicio')
                    ->whereNull('hora_fin')
                    ->orWhere(function ($sub) use ($horaInicio, $horaFin): void {
                        $sub->where('hora_inicio', '<', $horaFin)
                            ->where('hora_fin', '>', $horaInicio);
                    });
            })
            ->orderByDesc('id')
            ->first();
    }

    private function solapa(
        string $inicioA,
        string $finA,
        ?string $inicioB,
        ?string $finB
    ): bool {
        if (! $inicioB || ! $finB) {
            return false;
        }

        return $inicioA < $finB && $finA > $inicioB;
    }
}
