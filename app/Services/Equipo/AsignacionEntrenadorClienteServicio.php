<?php

namespace App\Services\Equipo;

use App\Services\Concerns\RegistraAuditoria;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AsignacionEntrenadorClienteServicio
{
    use RegistraAuditoria;

    private const ORDEN_DIAS = ['LUNES' => 1, 'MARTES' => 2, 'MIERCOLES' => 3, 'JUEVES' => 4, 'VIERNES' => 5, 'SABADO' => 6, 'DOMINGO' => 7];

    public function listarPorEntrenador(int $entrenadorId, ?string $estado = 'ACTIVO'): array
    {
        $items = $this->consultaBase()
            ->where('a.entrenador_id', $entrenadorId)
            ->when($estado, fn ($q) => $q->where('a.estado', $estado))
            ->orderBy('hb.hora_inicio')
            ->get();

        return $this->mapearDias($items)->all();
    }

    public function listarPorDeportista(int $deportistaId, ?string $estado = 'ACTIVO'): array
    {
        $items = $this->consultaBase()
            ->where('a.deportista_id', $deportistaId)
            ->when($estado, fn ($q) => $q->where('a.estado', $estado))
            ->orderBy('hb.hora_inicio')
            ->get();

        return $this->mapearDias($items)->all();
    }

    public function asignar(array $datos): object
    {
        return DB::transaction(function () use ($datos) {
            $datos = $this->resolverMembresiaYSede($datos);
            $this->validarCompatibilidadMembresia($datos);

            if (! empty($datos['entrenador_horario_id'])) {
                $this->validarHorarioVigentePerteneceAEntrenador(
                    (int) $datos['entrenador_id'],
                    (int) $datos['entrenador_horario_id']
                );
                $this->validarDuplicadoHorarioVigente(
                    (int) $datos['deportista_id'],
                    (int) $datos['entrenador_id'],
                    (int) $datos['entrenador_horario_id']
                );
                $this->validarCapacidadHorarioVigente(
                    (int) $datos['entrenador_id'],
                    (int) $datos['entrenador_horario_id']
                );
                $this->validarCruceDeHorario(
                    (int) $datos['deportista_id'],
                    (int) $datos['entrenador_horario_id']
                );
            } elseif (! empty($datos['horario_bloque_id'])) {
                $this->validarHorarioPerteneceAEntrenador((int) $datos['entrenador_id'], (int) $datos['horario_bloque_id']);
                $this->validarDuplicado((int) $datos['deportista_id'], (int) $datos['horario_bloque_id']);
                $this->validarCapacidad((int) $datos['horario_bloque_id']);
            }

            $datos['tipo_asignacion'] = $datos['tipo_asignacion'] ?? 'SEGUIMIENTO';
            $datos['estado'] = 'ACTIVO';
            $datos['fecha_inicio'] = $datos['fecha_inicio'] ?? now('America/Guayaquil')->toDateString();
            $datos['created_at'] = now();
            $datos['updated_at'] = now();

            $id = DB::table('entrenamiento.asignaciones_entrenador_cliente')->insertGetId($datos);

            $asignacion = $this->mapearDias(collect([$this->consultaBase()->where('a.id', $id)->first()]))->first();
            $this->auditar('entrenamiento', 'CREAR', 'entrenamiento.asignaciones_entrenador_cliente', $id, null, $asignacion);
            return $asignacion;
        });
    }

    private function resolverMembresiaYSede(array $datos): array
    {
        $membresia = ! empty($datos['membresia_id'])
            ? DB::table('membresias.membresias as m')
                ->join('membresias.planes as p', 'p.id', '=', 'm.plan_id')
                ->where('m.id', (int) $datos['membresia_id'])
                ->where('m.deportista_id', (int) $datos['deportista_id'])
                ->where('m.estado', 'ACTIVA')
                ->where('p.requiere_entrenador', true)
                ->select('m.*', 'p.requiere_entrenador')
                ->first()
            : DB::table('membresias.membresias as m')
                ->join('membresias.planes as p', 'p.id', '=', 'm.plan_id')
                ->where('m.deportista_id', (int) $datos['deportista_id'])
                ->where('p.requiere_entrenador', true)
                ->where('m.estado', 'ACTIVA')
                ->orderByDesc('m.fecha_inicio')
                ->select('m.*', 'p.requiere_entrenador')
                ->first();

        if (! $membresia) {
            throw ValidationException::withMessages([
                'membresia_id' => 'El cliente necesita una membresía activa y pagada que incluya entrenador.',
            ]);
        }

        $datos['membresia_id'] = (int) $membresia->id;
        $datos['sede_id'] = (int) ($datos['sede_id'] ?? $membresia->sede_id);

        return $datos;
    }

    private function validarCompatibilidadMembresia(array $datos): void
    {
        $membresia = DB::table('membresias.membresias')->where('id', $datos['membresia_id'])->first();

        $sedeHabilitada = DB::table('membresias.membresia_sedes')
            ->where('membresia_id', $membresia->id)
            ->where('sede_id', $datos['sede_id'])
            ->where('activo', true)
            ->exists();

        if (! $sedeHabilitada) {
            throw ValidationException::withMessages([
                'sede_id' => 'La sede del horario no está habilitada en la membresía.',
            ]);
        }

        $servicioCompatible = DB::table('membresias.plan_servicios as ps')
            ->join('entrenamiento.entrenador_servicios as es', function ($join) use ($datos): void {
                $join->on('es.servicio_id', '=', 'ps.servicio_id')
                    ->where('es.entrenador_id', '=', (int) $datos['entrenador_id'])
                    ->where('es.activo', true);
            })
            ->where('ps.plan_id', $membresia->plan_id)
            ->where('ps.activo', true)
            ->exists();

        if (! $servicioCompatible) {
            throw ValidationException::withMessages([
                'entrenador_id' => 'El entrenador no imparte ninguno de los servicios incluidos en la membresía.',
            ]);
        }

        if (! empty($datos['entrenador_horario_id'])) {
            $horarioEnSede = DB::table('agenda.entrenador_horario_franjas')
                ->where('entrenador_horario_id', (int) $datos['entrenador_horario_id'])
                ->where('sede_id', (int) $datos['sede_id'])
                ->where('activo', true)
                ->exists();

            if (! $horarioEnSede) {
                throw ValidationException::withMessages([
                    'entrenador_horario_id' => 'El horario no tiene franjas activas en la sede de la membresía.',
                ]);
            }
        }
    }

    private function validarCruceDeHorario(int $deportistaId, int $horarioId): void
    {
        $cruce = DB::table('agenda.entrenador_horario_franjas as nueva')
            ->join('agenda.entrenador_horario_franjas as existente', function ($join): void {
                $join->on('existente.dia_semana', '=', 'nueva.dia_semana')
                    ->whereColumn('existente.hora_inicio', '<', 'nueva.hora_fin')
                    ->whereColumn('existente.hora_fin', '>', 'nueva.hora_inicio')
                    ->where('existente.activo', true);
            })
            ->join('entrenamiento.asignaciones_entrenador_cliente as a', 'a.entrenador_horario_id', '=', 'existente.entrenador_horario_id')
            ->where('nueva.entrenador_horario_id', $horarioId)
            ->where('nueva.activo', true)
            ->where('a.deportista_id', $deportistaId)
            ->where('a.estado', 'ACTIVO')
            ->exists();

        if ($cruce) {
            throw ValidationException::withMessages([
                'entrenador_horario_id' => 'El cliente ya tiene una asignación activa que se cruza con este horario.',
            ]);
        }
    }

    public function actualizarObservaciones(int $id, ?string $observaciones): object
    {
        return DB::transaction(function () use ($id, $observaciones) {
            $antes = DB::table('entrenamiento.asignaciones_entrenador_cliente')
                ->where('id', $id)
                ->first();

            if (! $antes) {
                throw ValidationException::withMessages([
                    'id' => 'La asignación no existe.',
                ]);
            }

            if (strtoupper((string) $antes->estado) !== 'ACTIVO') {
                throw ValidationException::withMessages([
                    'id' => 'Solo se pueden editar las observaciones de la asignación vigente.',
                ]);
            }

            DB::table('entrenamiento.asignaciones_entrenador_cliente')
                ->where('id', $id)
                ->update([
                    'observaciones' => $observaciones,
                    'updated_at' => now(),
                ]);

            $despues = $this->mapearDias(
                collect([$this->consultaBase()->where('a.id', $id)->first()])
            )->first();

            $this->auditar(
                'entrenamiento',
                'ACTUALIZAR',
                'entrenamiento.asignaciones_entrenador_cliente',
                $id,
                $antes,
                $despues,
                'Observaciones de asignación actualizadas.'
            );

            return $despues;
        });
    }

    public function inactivar(int $id): object
    {
        return DB::transaction(function () use ($id) {
            $antes = DB::table('entrenamiento.asignaciones_entrenador_cliente')
                ->where('id', $id)
                ->first();

            if (! $antes) {
                throw ValidationException::withMessages([
                    'id' => 'La asignación no existe.',
                ]);
            }

            if (strtoupper((string) $antes->estado) !== 'ACTIVO') {
                return $antes;
            }

            DB::table('entrenamiento.asignaciones_entrenador_cliente')
                ->where('id', $id)
                ->update([
                    'estado' => 'INACTIVO',
                    'fecha_fin' => now('America/Guayaquil')->toDateString(),
                    'updated_at' => now(),
                ]);

            $despues = $this->mapearDias(
                collect([$this->consultaBase()->where('a.id', $id)->first()])
            )->first();

            $this->auditar(
                'entrenamiento',
                'ACTUALIZAR',
                'entrenamiento.asignaciones_entrenador_cliente',
                $id,
                $antes,
                $despues,
                'Asignación inactivada; se conserva para trazabilidad.'
            );

            return $despues;
        });
    }

    public function finalizar(int $id): object
    {
        $antes = DB::table('entrenamiento.asignaciones_entrenador_cliente')->where('id', $id)->first();

        DB::table('entrenamiento.asignaciones_entrenador_cliente')
            ->where('id', $id)
            ->update(['estado' => 'FINALIZADO', 'fecha_fin' => now('America/Guayaquil')->toDateString(), 'updated_at' => now()]);

        $despues = DB::table('entrenamiento.asignaciones_entrenador_cliente')->where('id', $id)->first();
        $this->auditar('entrenamiento', 'ACTUALIZAR', 'entrenamiento.asignaciones_entrenador_cliente', $id, $antes, $despues, 'Asignación finalizada.');
        return $despues;
    }

    private function consultaBase()
    {
        $bloques = DB::table('agenda.horario_bloques as hb')
            ->join('servicios.servicios as sv', 'hb.servicio_id', '=', 'sv.id')
            ->leftJoin('agenda.horarios_servicio as hs', function ($join): void {
                $join->on('hs.horario_bloque_id', '=', 'hb.id')->where('hs.activo', true);
            })
            ->leftJoin('institucional.sedes as sd', 'hs.sede_id', '=', 'sd.id_sede')
            ->groupBy('hb.id', 'hb.nombre', 'sv.nombre')
            ->select(
                'hb.id',
                'hb.nombre',
                'sv.nombre as servicio_nombre',
                DB::raw('MIN(hs.hora_inicio) as hora_inicio'),
                DB::raw('MAX(hs.hora_fin) as hora_fin'),
                DB::raw('MAX(hs.capacidad) as capacidad'),
                DB::raw("STRING_AGG(DISTINCT sd.nombre, ', ') as sede_nombre"),
                DB::raw("STRING_AGG(DISTINCT hs.dia_semana, ',') as dias_text")
            );

        $horariosVigentes = DB::table('agenda.entrenador_horarios as eh')
            ->leftJoin('agenda.entrenador_horario_franjas as ehf', function ($join): void {
                $join->on('ehf.entrenador_horario_id', '=', 'eh.id')->where('ehf.activo', true);
            })
            ->leftJoin('institucional.sedes as esd', 'esd.id_sede', '=', 'ehf.sede_id')
            ->groupBy('eh.id', 'eh.tipo_horario', 'eh.fecha_inicio', 'eh.fecha_fin')
            ->select(
                'eh.id',
                'eh.tipo_horario',
                'eh.fecha_inicio',
                'eh.fecha_fin',
                DB::raw('MIN(ehf.hora_inicio) as hora_inicio'),
                DB::raw('MAX(ehf.hora_fin) as hora_fin'),
                DB::raw("STRING_AGG(DISTINCT ehf.dia_semana, ',') as dias_text"),
                DB::raw("STRING_AGG(DISTINCT esd.nombre, ', ') as sede_nombre")
            );

        return DB::table('entrenamiento.asignaciones_entrenador_cliente as a')
            ->leftJoinSub($bloques, 'hb', 'a.horario_bloque_id', '=', 'hb.id')
            ->leftJoinSub($horariosVigentes, 'eh', 'a.entrenador_horario_id', '=', 'eh.id')
            ->join('entrenamiento.entrenadores as e', 'a.entrenador_id', '=', 'e.id')
            ->leftJoin('personas.personas as pe', 'e.persona_id', '=', 'pe.id')
            ->leftJoin('seguridad.users as ue', 'e.usuario_id', '=', 'ue.id')
            ->join('clientes.deportistas as d', 'a.deportista_id', '=', 'd.id')
            ->leftJoin('personas.personas as pd', 'd.persona_id', '=', 'pd.id')
            ->leftJoin('seguridad.users as ud', 'd.usuario_id', '=', 'ud.id')
            ->select(
                'a.*',
                DB::raw("COALESCE(hb.nombre, CASE WHEN eh.id IS NOT NULL THEN 'Horario vigente' END) as horario_nombre"),
                'hb.servicio_nombre',
                DB::raw('COALESCE(eh.dias_text, hb.dias_text) as dias_text'),
                DB::raw('COALESCE(eh.hora_inicio, hb.hora_inicio) as hora_inicio'),
                DB::raw('COALESCE(eh.hora_fin, hb.hora_fin) as hora_fin'),
                'hb.capacidad',
                DB::raw('COALESCE(eh.sede_nombre, hb.sede_nombre) as sede_nombre'),
                'eh.tipo_horario as horario_tipo',
                'eh.fecha_inicio as horario_fecha_inicio',
                'eh.fecha_fin as horario_fecha_fin',
                DB::raw('COALESCE(pe.nombre_completo, ue.name) as entrenador_nombre'),
                DB::raw('COALESCE(pe.nombres, ue.nombres) as entrenador_nombres'),
                DB::raw('COALESCE(pe.apellidos, ue.apellidos) as entrenador_apellidos'),
                DB::raw('COALESCE(pd.nombre_completo, ud.name) as deportista_nombre'),
                DB::raw('COALESCE(pd.nombres, pd.nombre_completo, ud.nombres) as deportista_nombres'),
                DB::raw('COALESCE(pd.apellidos, ud.apellidos) as deportista_apellidos'),
                'd.codigo_deportista'
            );
    }

    private function mapearDias($items)
    {
        return collect($items)->filter()->map(function ($fila) {
            $dias = collect(explode(',', $fila->dias_text ?? ''))
                ->filter()
                ->unique()
                ->sortBy(fn ($dia) => self::ORDEN_DIAS[$dia] ?? 99)
                ->values();

            $fila->dia_semana = $dias->implode(', ');
            unset($fila->dias_text);

            return $fila;
        })->values();
    }

    private function validarCapacidadHorarioVigente(int $entrenadorId, int $entrenadorHorarioId): void
    {
        $capacidad = (int) (DB::table('agenda.entrenador_horarios')
            ->where('id', $entrenadorHorarioId)
            ->where('entrenador_id', $entrenadorId)
            ->value('capacidad') ?? 15);

        $asignados = DB::table('entrenamiento.asignaciones_entrenador_cliente')
            ->where('entrenador_id', $entrenadorId)
            ->where('entrenador_horario_id', $entrenadorHorarioId)
            ->where('estado', 'ACTIVO')
            ->count();

        if ($asignados >= $capacidad) {
            throw ValidationException::withMessages([
                'entrenador_horario_id' => 'El horario del entrenador ya alcanzó su capacidad máxima.',
            ]);
        }
    }

    private function validarHorarioVigentePerteneceAEntrenador(int $entrenadorId, int $entrenadorHorarioId): void
    {
        $hoy = now('America/Guayaquil')->toDateString();

        $existe = DB::table('agenda.entrenador_horarios')
            ->where('id', $entrenadorHorarioId)
            ->where('entrenador_id', $entrenadorId)
            ->where('activo', true)
            ->where(function ($q) use ($hoy): void {
                $q->whereNull('fecha_inicio')->orWhereDate('fecha_inicio', '<=', $hoy);
            })
            ->where(function ($q) use ($hoy): void {
                $q->whereNull('fecha_fin')->orWhereDate('fecha_fin', '>=', $hoy);
            })
            ->exists();

        if (! $existe) {
            throw ValidationException::withMessages([
                'entrenador_horario_id' => 'El horario seleccionado no pertenece al entrenador o no está vigente.',
            ]);
        }
    }

    private function validarDuplicadoHorarioVigente(int $deportistaId, int $entrenadorId, int $entrenadorHorarioId): void
    {
        $existe = DB::table('entrenamiento.asignaciones_entrenador_cliente')
            ->where('deportista_id', $deportistaId)
            ->where('entrenador_id', $entrenadorId)
            ->where('entrenador_horario_id', $entrenadorHorarioId)
            ->where('estado', 'ACTIVO')
            ->exists();

        if ($existe) {
            throw ValidationException::withMessages([
                'deportista_id' => 'El cliente ya está asignado a este entrenador con ese horario vigente.',
            ]);
        }
    }

    private function validarHorarioPerteneceAEntrenador(int $entrenadorId, int $horarioBloqueId): void
    {
        $existe = DB::table('agenda.horario_entrenadores')
            ->where('entrenador_id', $entrenadorId)
            ->where('horario_bloque_id', $horarioBloqueId)
            ->where('activo', true)
            ->exists();

        if (! $existe) {
            throw ValidationException::withMessages([
                'horario_bloque_id' => 'El horario no pertenece al entrenador seleccionado.',
            ]);
        }
    }

    private function validarDuplicado(int $deportistaId, int $horarioBloqueId): void
    {
        $existe = DB::table('entrenamiento.asignaciones_entrenador_cliente')
            ->where('deportista_id', $deportistaId)
            ->where('horario_bloque_id', $horarioBloqueId)
            ->where('estado', 'ACTIVO')
            ->exists();

        if ($existe) {
            throw ValidationException::withMessages([
                'deportista_id' => 'El cliente ya tiene una asignación activa en ese horario.',
            ]);
        }
    }

    private function validarCapacidad(int $horarioBloqueId): void
    {
        $capacidad = DB::table('agenda.horarios_servicio')
            ->where('horario_bloque_id', $horarioBloqueId)
            ->where('activo', true)
            ->max('capacidad');

        if (! $capacidad) {
            return;
        }

        $ocupados = DB::table('entrenamiento.asignaciones_entrenador_cliente')
            ->where('horario_bloque_id', $horarioBloqueId)
            ->where('estado', 'ACTIVO')
            ->count();

        if ($ocupados >= (int) $capacidad) {
            throw ValidationException::withMessages([
                'horario_bloque_id' => 'El horario seleccionado ya alcanzó su capacidad.',
            ]);
        }
    }

    /**
     * Entrenador del cliente para la app (Mi entrenador): datos de la asignación
     * activa y su horario. Si tiene un turno asignado (Horarios de clases) se
     * muestran los días y horas de ese turno; si no, el horario del entrenador.
     */
    public function entrenadorDelCliente(int $deportistaId): ?object
    {
        $entrenador = DB::table('entrenamiento.asignaciones_entrenador_cliente as a')
            ->join('entrenamiento.entrenadores as e', 'e.id', '=', 'a.entrenador_id')
            ->join('seguridad.users as u', 'u.id', '=', 'e.usuario_id')
            ->leftJoin('institucional.sedes as s', 's.id_sede', '=', 'a.sede_id')
            ->leftJoin('agenda.horario_bloques as hb', 'hb.id', '=', 'a.horario_bloque_id')
            ->where('a.deportista_id', $deportistaId)->whereIn('a.estado', ['ACTIVA', 'ACTIVO'])
            ->orderByDesc('a.fecha_inicio')
            ->first(['e.id', 'u.name', 'e.especialidad', 'e.tipo', 'a.tipo_asignacion', 'a.fecha_inicio', 'a.fecha_fin',
                'a.observaciones', 's.nombre as sede', 'a.sede_id', 'a.entrenador_horario_id as horario_id',
                'a.horario_bloque_id', 'hb.nombre as turno_nombre']);
        if (! $entrenador) {
            return null;
        }

        $ordenDias = "CASE dia_semana WHEN 'LUNES' THEN 1 WHEN 'MARTES' THEN 2 WHEN 'MIERCOLES' THEN 3 WHEN 'JUEVES' THEN 4 WHEN 'VIERNES' THEN 5 WHEN 'SABADO' THEN 6 ELSE 7 END";

        if ($entrenador->horario_bloque_id) {
            $entrenador->horario_origen = 'TURNO';
            $entrenador->horarios = DB::table('agenda.horarios_servicio')
                ->where('horario_bloque_id', $entrenador->horario_bloque_id)->where('activo', true)
                ->when($entrenador->sede_id, fn ($q) => $q->where('sede_id', $entrenador->sede_id))
                ->orderByRaw($ordenDias)->orderBy('hora_inicio')
                ->get(['dia_semana', 'hora_inicio', 'hora_fin']);
            if ($entrenador->horarios->isNotEmpty()) {
                return $entrenador;
            }
        }

        $horarioIds = $entrenador->horario_id
            ? collect([$entrenador->horario_id])
            : DB::table('agenda.entrenador_horarios')->where('entrenador_id', $entrenador->id)->where('activo', true)->pluck('id');
        $entrenador->horario_origen = 'HORARIO_ENTRENADOR';
        $entrenador->horarios = DB::table('agenda.entrenador_horario_franjas')->whereIn('entrenador_horario_id', $horarioIds)
            ->where('activo', true)->orderByRaw($ordenDias)->orderBy('hora_inicio')->get(['dia_semana', 'hora_inicio', 'hora_fin']);

        return $entrenador;
    }
}
