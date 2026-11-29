<?php

namespace App\Services\Agenda;

use App\Services\Concerns\RegistraAuditoria;
use App\Services\Concerns\FiltraConsultas;
use Illuminate\Support\Facades\DB;

/**
 * Horarios de servicio: bloque (cabecera) y combinaciones por sede, día, hora y cupo.
 */
class HorarioServicio
{
    use RegistraAuditoria, FiltraConsultas;

    public function listarHorarios(array $filtros)
    {
        if (! empty($filtros['detalle'])) {
            return $this->listarHorariosDetalle($filtros);
        }

        $query = DB::table('agenda.horario_bloques')
            ->join('servicios.servicios', 'agenda.horario_bloques.servicio_id', '=', 'servicios.servicios.id')
            ->leftJoin('agenda.horarios_servicio as horarios', 'agenda.horario_bloques.id', '=', 'horarios.horario_bloque_id')
            ->leftJoin('institucional.sedes', 'horarios.sede_id', '=', 'institucional.sedes.id_sede')
            ->select(
                'agenda.horario_bloques.*',
                'servicios.servicios.nombre as servicio_nombre',
                'servicios.servicios.requiere_reserva',
                DB::raw('MAX(horarios.entrenador_id) as entrenador_id'),
                DB::raw("(SELECT COALESCE(u.name, CONCAT_WS(' ', u.nombres, u.apellidos)) FROM entrenamiento.entrenadores e JOIN seguridad.users u ON u.id = e.usuario_id WHERE e.id = MAX(horarios.entrenador_id)) as entrenador_nombre"),
                DB::raw('MIN(horarios.hora_inicio) as hora_inicio'),
                DB::raw('MAX(horarios.hora_fin) as hora_fin'),
                DB::raw('MAX(horarios.capacidad) as capacidad'),
                DB::raw('COUNT(horarios.id) as total_detalles'),
                DB::raw("STRING_AGG(DISTINCT horarios.sede_id::text, ',') as sede_ids_text"),
                DB::raw("STRING_AGG(DISTINCT institucional.sedes.nombre, ', ') as sedes_text"),
                DB::raw("STRING_AGG(DISTINCT horarios.dia_semana, ',') as dias_text")
            );

        $this->buscar($query, $filtros['busqueda'] ?? null, ['agenda.horario_bloques.nombre', 'servicios.servicios.nombre', 'institucional.sedes.nombre', 'horarios.dia_semana']);
        $this->filtrarTexto($query, 'servicios.servicios.nombre', $filtros['servicio'] ?? null);
        $this->filtrarTexto($query, 'institucional.sedes.nombre', $filtros['sede'] ?? null);
        $this->filtrarTexto($query, 'horarios.dia_semana', $filtros['dia'] ?? null);
        $this->filtrarBooleano($query, 'agenda.horario_bloques.activo', $filtros['estado'] ?? null);

        // Filtro por entrenador a cargo (nombres; "Sin entrenador" = turnos libres).
        $entrenadores = array_values(array_filter((array) ($filtros['entrenador'] ?? [])));
        if ($entrenadores) {
            $sin = in_array('Sin entrenador', $entrenadores, true);
            $ids = DB::table('entrenamiento.entrenadores as e')->join('seguridad.users as u', 'u.id', '=', 'e.usuario_id')
                ->whereIn(DB::raw("COALESCE(u.name, CONCAT_WS(' ', u.nombres, u.apellidos))"), $entrenadores)->pluck('e.id')->all();
            $query->where(function ($q) use ($ids, $sin): void {
                $q->whereIn('horarios.entrenador_id', $ids ?: [0]);
                if ($sin) {
                    $q->orWhereNull('horarios.entrenador_id');
                }
            });
        }

        $paginador = $query
            ->groupBy('agenda.horario_bloques.id', 'servicios.servicios.nombre', 'servicios.servicios.requiere_reserva')
            ->orderBy('agenda.horario_bloques.nombre')
            ->paginate($filtros['per_page'] ?? 5, ['*'], 'page', $filtros['page'] ?? 1);

        $ordenDias = ['LUNES' => 1, 'MARTES' => 2, 'MIERCOLES' => 3, 'JUEVES' => 4, 'VIERNES' => 5, 'SABADO' => 6, 'DOMINGO' => 7];
        $paginador->getCollection()->transform(function ($item) use ($ordenDias) {
            $item->sede_ids = collect(explode(',', $item->sede_ids_text ?? ''))->filter()->map(fn ($id) => (int) $id)->values()->all();
            $item->dias_semana = collect(explode(',', $item->dias_text ?? ''))->filter()->sortBy(fn ($dia) => $ordenDias[$dia] ?? 99)->values()->all();
            $item->sede_nombre = $item->sedes_text;
            $item->dia_semana = $item->dias_semana ? implode(', ', $item->dias_semana) : null;
            unset($item->sede_ids_text, $item->dias_text);
            return $item;
        });

        return $paginador;
    }

    private function listarHorariosDetalle(array $filtros)
    {
        $query = DB::table('agenda.horarios_servicio')
            ->join('servicios.servicios', 'agenda.horarios_servicio.servicio_id', '=', 'servicios.servicios.id')
            ->join('institucional.sedes', 'agenda.horarios_servicio.sede_id', '=', 'institucional.sedes.id_sede')
            ->select(
                'agenda.horarios_servicio.*',
                'servicios.servicios.nombre as servicio_nombre',
                'institucional.sedes.nombre as sede_nombre'
            );

        $query;
        $this->buscar($query, $filtros['busqueda'] ?? null, ['agenda.horarios_servicio.nombre', 'servicios.servicios.nombre', 'institucional.sedes.nombre', 'agenda.horarios_servicio.dia_semana']);
        $this->filtrarTexto($query, 'servicios.servicios.nombre', $filtros['servicio'] ?? null);
        $this->filtrarTexto($query, 'institucional.sedes.nombre', $filtros['sede'] ?? null);
        $this->filtrarTexto($query, 'agenda.horarios_servicio.dia_semana', $filtros['dia'] ?? null);
        $this->filtrarBooleano($query, 'agenda.horarios_servicio.activo', $filtros['estado'] ?? null);

        return $query->orderByRaw("CASE agenda.horarios_servicio.dia_semana WHEN 'LUNES' THEN 1 WHEN 'MARTES' THEN 2 WHEN 'MIERCOLES' THEN 3 WHEN 'JUEVES' THEN 4 WHEN 'VIERNES' THEN 5 WHEN 'SABADO' THEN 6 ELSE 7 END")
            ->orderBy('agenda.horarios_servicio.hora_inicio')
            ->orderBy('agenda.horarios_servicio.nombre')
            ->paginate($filtros['per_page'] ?? 5, ['*'], 'page', $filtros['page'] ?? 1);
    }

    public function guardarHorarioBloque(array $datos, array $sedeIds, array $diasSemana, ?int $id = null): object
    {
        return DB::transaction(function () use ($datos, $sedeIds, $diasSemana, $id) {
            $bloque = [
                'nombre' => $datos['nombre'] ?? null,
                'servicio_id' => $datos['servicio_id'],
                'activo' => $datos['activo'] ?? true,
                'updated_at' => now(),
            ];

            if ($id) {
                DB::table('agenda.horario_bloques')->where('id', $id)->update($bloque);
                $bloqueId = $id;
            } else {
                $bloque['created_at'] = now();
                $bloqueId = DB::table('agenda.horario_bloques')->insertGetId($bloque);
            }

            $combinacionesActivas = [];
            foreach (array_values(array_unique($sedeIds)) as $sedeId) {
                foreach (array_values(array_unique($diasSemana)) as $diaSemana) {
                    $combinacionesActivas[] = "{$sedeId}|{$diaSemana}";
                    $detalle = DB::table('agenda.horarios_servicio')
                        ->where('horario_bloque_id', $bloqueId)
                        ->where('sede_id', (int) $sedeId)
                        ->where('dia_semana', $diaSemana)
                        ->first();

                    $detalleDatos = [
                        'horario_bloque_id' => $bloqueId,
                        'nombre' => $datos['nombre'] ?? null,
                        'servicio_id' => $datos['servicio_id'],
                        'sede_id' => (int) $sedeId,
                        'entrenador_id' => $datos['entrenador_id'] ?? null,
                        'dia_semana' => $diaSemana,
                        'hora_inicio' => $datos['hora_inicio'],
                        'hora_fin' => $datos['hora_fin'],
                        'capacidad' => $datos['capacidad'],
                        'activo' => $datos['activo'] ?? true,
                    ];

                    $detalle
                        ? $this->guardarHorario($detalleDatos, $detalle->id)
                        : $this->guardarHorario($detalleDatos);
                }
            }

            DB::table('agenda.horarios_servicio')
                ->where('horario_bloque_id', $bloqueId)
                ->get()
                ->each(function ($detalle) use ($combinacionesActivas): void {
                    if (! in_array("{$detalle->sede_id}|{$detalle->dia_semana}", $combinacionesActivas, true)) {
                        DB::table('agenda.horarios_servicio')
                            ->where('id', $detalle->id)
                            ->update(['activo' => false, 'updated_at' => now()]);
                    }
                });

            $this->sincronizarEntrenador($bloqueId, isset($datos['entrenador_id']) ? (int) $datos['entrenador_id'] : null);

            $bloqueDespues = $this->obtenerHorarioBloque($bloqueId);
            $this->auditar('gimnasio', $id ? 'ACTUALIZAR' : 'CREAR', 'agenda.horario_bloques', $bloqueId, null, $bloqueDespues);
            return $bloqueDespues;
        });
    }

    public function listarDetalleHorarioBloque(int $id): array
    {
        $bloque = $this->obtenerHorarioBloque($id);
        $detalles = DB::table('agenda.horarios_servicio')
            ->join('institucional.sedes', 'agenda.horarios_servicio.sede_id', '=', 'institucional.sedes.id_sede')
            ->where('agenda.horarios_servicio.horario_bloque_id', $id)
            ->orderByRaw("CASE agenda.horarios_servicio.dia_semana WHEN 'LUNES' THEN 1 WHEN 'MARTES' THEN 2 WHEN 'MIERCOLES' THEN 3 WHEN 'JUEVES' THEN 4 WHEN 'VIERNES' THEN 5 WHEN 'SABADO' THEN 6 ELSE 7 END")
            ->orderBy('agenda.horarios_servicio.hora_inicio')
            ->orderBy('institucional.sedes.nombre')
            ->get(['agenda.horarios_servicio.*', 'institucional.sedes.nombre as sede_nombre'])
            ->all();

        return [
            'bloque' => $bloque,
            'detalles' => $detalles,
        ];
    }

    public function desactivarHorarioBloque(int $id): object
    {
        DB::transaction(function () use ($id): void {
            DB::table('agenda.horario_bloques')
                ->where('id', $id)
                ->update(['activo' => false, 'updated_at' => now()]);

            DB::table('agenda.horarios_servicio')
                ->where('horario_bloque_id', $id)
                ->update(['activo' => false, 'updated_at' => now()]);
        });

        $bloque = $this->obtenerHorarioBloque($id);
        $this->auditar('gimnasio', 'ACTUALIZAR', 'agenda.horario_bloques', $id, null, $bloque, 'Horario desactivado.');
        return $bloque;
    }

    public function eliminarHorarioBloque(int $id): object
    {
        return DB::transaction(function () use ($id): object {
            $detalleIds = DB::table('agenda.horarios_servicio')
                ->where('horario_bloque_id', $id)
                ->pluck('id');

            $tieneReservas = DB::table('agenda.reservas_dia')
                ->whereIn('horario_id', $detalleIds)
                ->exists();

            if (! $tieneReservas) {
                DB::table('agenda.horarios_servicio')->where('horario_bloque_id', $id)->delete();
                DB::table('agenda.horario_bloques')->where('id', $id)->delete();

                $resultado = (object) [
                    'id' => $id,
                    'eliminado' => true,
                    'tipo_eliminacion' => 'fisica',
                ];
                $this->auditar('gimnasio', 'ELIMINAR', 'agenda.horario_bloques', $id, null, null, 'Horario eliminado definitivamente.');
                return $resultado;
            }

            DB::table('agenda.horario_bloques')
                ->where('id', $id)
                ->update(['activo' => false, 'updated_at' => now()]);

            DB::table('agenda.horarios_servicio')
                ->where('horario_bloque_id', $id)
                ->update(['activo' => false, 'updated_at' => now()]);

            $resultado = (object) [
                'id' => $id,
                'eliminado' => true,
                'tipo_eliminacion' => 'logica',
            ];
            $this->auditar('gimnasio', 'ACTUALIZAR', 'agenda.horario_bloques', $id, null, $resultado, 'Horario desactivado por tener reservas asociadas.');
            return $resultado;
        });
    }

    private function guardarHorario(array $datos, ?int $id = null): object
    {
        $datos['updated_at'] = now();
        if ($id) {
            DB::table('agenda.horarios_servicio')->where('id', $id)->update($datos);
            return $this->obtenerHorario($id);
        }

        $datos['created_at'] = now();
        $id = DB::table('agenda.horarios_servicio')->insertGetId($datos);
        return $this->obtenerHorario($id);
    }

    private function obtenerHorario(int $id): object
    {
        return DB::table('agenda.horarios_servicio')
            ->join('servicios.servicios', 'agenda.horarios_servicio.servicio_id', '=', 'servicios.servicios.id')
            ->join('institucional.sedes', 'agenda.horarios_servicio.sede_id', '=', 'institucional.sedes.id_sede')
            ->select('agenda.horarios_servicio.*', 'servicios.servicios.nombre as servicio_nombre', 'institucional.sedes.nombre as sede_nombre')
            ->where('agenda.horarios_servicio.id', $id)
            ->first();
    }

    private function obtenerHorarioBloque(int $id): object
    {
        $bloque = DB::table('agenda.horario_bloques')
            ->join('servicios.servicios', 'agenda.horario_bloques.servicio_id', '=', 'servicios.servicios.id')
            ->select('agenda.horario_bloques.*', 'servicios.servicios.nombre as servicio_nombre')
            ->where('agenda.horario_bloques.id', $id)
            ->first();

        $detalles = DB::table('agenda.horarios_servicio')
            ->join('institucional.sedes', 'agenda.horarios_servicio.sede_id', '=', 'institucional.sedes.id_sede')
            ->where('agenda.horarios_servicio.horario_bloque_id', $id)
            ->where('agenda.horarios_servicio.activo', true)
            ->get(['agenda.horarios_servicio.*', 'institucional.sedes.nombre as sede_nombre']);

        $ordenDias = ['LUNES' => 1, 'MARTES' => 2, 'MIERCOLES' => 3, 'JUEVES' => 4, 'VIERNES' => 5, 'SABADO' => 6, 'DOMINGO' => 7];
        $bloque->sede_ids = $detalles->pluck('sede_id')->unique()->values()->all();
        $bloque->dias_semana = $detalles->pluck('dia_semana')->unique()->sortBy(fn ($dia) => $ordenDias[$dia] ?? 99)->values()->all();
        $bloque->sede_nombre = $detalles->pluck('sede_nombre')->unique()->implode(', ');
        $bloque->dia_semana = implode(', ', $bloque->dias_semana);
        $bloque->hora_inicio = optional($detalles->first())->hora_inicio;
        $bloque->hora_fin = optional($detalles->first())->hora_fin;
        $bloque->capacidad = optional($detalles->first())->capacidad;
        $bloque->total_detalles = $detalles->count();
        $bloque->entrenador_id = optional($detalles->first())->entrenador_id;
        $bloque->entrenador_nombre = $bloque->entrenador_id ? $this->nombreEntrenador((int) $bloque->entrenador_id) : null;

        return $bloque;
    }

    /**
     * Entrenadores activos cuyo horario vigente (Equipo → Entrenadores) cubre
     * ese rango de horas, en esa sede, todos los días indicados.
     */
    public function entrenadoresQueCubren(int $sedeId, array $dias, string $horaInicio, string $horaFin): array
    {
        $hoy = now('America/Guayaquil')->toDateString();
        $dias = array_values(array_unique($dias));

        return DB::table('entrenamiento.entrenadores as e')
            ->join('seguridad.users as u', 'u.id', '=', 'e.usuario_id')
            ->where('e.estado', 'ACTIVO')
            ->whereRaw('(
                SELECT COUNT(DISTINCT f.dia_semana)
                FROM agenda.entrenador_horarios eh
                JOIN agenda.entrenador_horario_franjas f ON f.entrenador_horario_id = eh.id AND f.activo
                WHERE eh.entrenador_id = e.id AND eh.activo
                  AND eh.fecha_inicio <= ? AND (eh.fecha_fin IS NULL OR eh.fecha_fin >= ?)
                  AND f.sede_id = ? AND f.dia_semana = ANY(?)
                  AND f.hora_inicio <= ? AND f.hora_fin >= ?
            ) = ?', [$hoy, $hoy, $sedeId, '{'.implode(',', $dias).'}', $horaInicio, $horaFin, count($dias)])
            ->orderBy('u.name')
            ->get(['e.id', DB::raw("COALESCE(u.name, CONCAT_WS(' ', u.nombres, u.apellidos)) as nombre")])
            ->map(fn ($x) => ['id' => (int) $x->id, 'nombre' => $x->nombre])
            ->all();
    }

    /** Lanza error si el entrenador no trabaja ese horario según su horario de Equipo. */
    public function validarEntrenador(int $entrenadorId, int $sedeId, array $dias, string $horaInicio, string $horaFin): void
    {
        $cubren = collect($this->entrenadoresQueCubren($sedeId, $dias, $horaInicio, $horaFin))->pluck('id');
        if (! $cubren->contains($entrenadorId)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'entrenador_id' => 'El entrenador no trabaja todos esos días de '.substr($horaInicio, 0, 5).' a '.substr($horaFin, 0, 5)
                    .' en esta sede según su horario (Equipo → Entrenadores). Ajuste su horario o elija otro entrenador.',
            ]);
        }
    }

    /**
     * Deja al entrenador elegido como responsable del turno (horario_entrenadores),
     * reutilizando las reglas de Equipo → Entrenadores (no puede tener dos turnos
     * que se crucen). Quita a los que estaban antes.
     */
    private function sincronizarEntrenador(int $bloqueId, ?int $entrenadorId): void
    {
        $equipo = app(\App\Services\Gimnasio\EntrenadorServicio::class);
        $actuales = DB::table('agenda.horario_entrenadores')
            ->where('horario_bloque_id', $bloqueId)->where('activo', true)->pluck('entrenador_id')->map(fn ($v) => (int) $v);

        foreach ($actuales as $actual) {
            if ($actual !== $entrenadorId) {
                $equipo->quitarHorario($actual, $bloqueId);
            }
        }
        if ($entrenadorId && ! $actuales->contains($entrenadorId)) {
            $equipo->asignarHorario($entrenadorId, $bloqueId);
        }
    }

    private function nombreEntrenador(int $entrenadorId): ?string
    {
        return DB::table('entrenamiento.entrenadores as e')->join('seguridad.users as u', 'u.id', '=', 'e.usuario_id')
            ->where('e.id', $entrenadorId)->selectRaw("COALESCE(u.name, CONCAT_WS(' ', u.nombres, u.apellidos)) as nombre")->value('nombre');
    }
}
