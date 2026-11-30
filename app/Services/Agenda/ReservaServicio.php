<?php

namespace App\Services\Agenda;

use App\Services\Concerns\RegistraAuditoria;
use App\Services\Concerns\FiltraConsultas;
use Illuminate\Support\Facades\DB;

/**
 * Reservas: listados de recepción y registro. Las reglas de cupo semanal,
 * llegada y "No asistió" están en ReservaSemanalServicio.
 */
class ReservaServicio
{
    use RegistraAuditoria, FiltraConsultas;

    public function listarReservasDia(array $filtros)
    {
        // El cliente puede no tener usuario de app: el nombre sale de la persona.
        $nombreCliente = "COALESCE(personas_cliente.nombre_completo, clientes.name, clientes.deportistas.codigo_deportista)";
        $query = DB::table('agenda.reservas_dia')
            ->join('clientes.deportistas', 'agenda.reservas_dia.cliente_id', '=', 'clientes.deportistas.id')
            ->leftJoin('seguridad.users as clientes', 'clientes.deportistas.usuario_id', '=', 'clientes.id')
            ->leftJoin('personas.personas as personas_cliente', 'personas_cliente.id', '=', 'clientes.deportistas.persona_id')
            ->join('servicios.servicios', 'agenda.reservas_dia.servicio_id', '=', 'servicios.servicios.id')
            ->leftJoin('institucional.sedes', 'agenda.reservas_dia.sede_id', '=', 'institucional.sedes.id_sede')
            ->select(
                'agenda.reservas_dia.*',
                DB::raw("{$nombreCliente} as cliente_nombre"),
                'clientes.deportistas.codigo_deportista',
                'servicios.servicios.nombre as servicio_nombre',
                'institucional.sedes.nombre as sede_nombre'
            );

        $this->buscar($query, $filtros['busqueda'] ?? null, [$nombreCliente, 'clientes.deportistas.codigo_deportista', 'servicios.servicios.nombre', 'institucional.sedes.nombre', 'agenda.reservas_dia.estado']);
        $this->filtrarTexto($query, DB::raw($nombreCliente), $filtros['cliente'] ?? null);
        $this->filtrarTexto($query, 'servicios.servicios.nombre', $filtros['servicio'] ?? null);
        $this->filtrarTexto($query, 'agenda.reservas_dia.estado', $filtros['estado'] ?? null);

        if (! empty($filtros['fecha'])) {
            $query->whereDate('agenda.reservas_dia.fecha', $filtros['fecha']);
        }

        return $query->orderByDesc('agenda.reservas_dia.fecha')->orderBy('agenda.reservas_dia.hora_inicio')
            ->paginate($filtros['per_page'] ?? 5, ['*'], 'page', $filtros['page'] ?? 1);
    }

    public function guardarReservaDia(array $datos, ?int $id = null): object
    {
        $antes = $id ? DB::table('agenda.reservas_dia')->where('id', $id)->first() : null;
        $datos['updated_at'] = now();
        if ($id) {
            DB::table('agenda.reservas_dia')->where('id', $id)->update($datos);
            $despues = $this->obtenerReservaDia($id);
            $this->auditar('gimnasio', 'ACTUALIZAR', 'agenda.reservas_dia', $id, $antes, $despues);
            return $despues;
        }

        $datos['created_at'] = now();
        $id = DB::table('agenda.reservas_dia')->insertGetId($datos);
        $despues = $this->obtenerReservaDia($id);
        $this->auditar('gimnasio', 'CREAR', 'agenda.reservas_dia', $id, null, $despues);
        return $despues;
    }

    private function obtenerReservaDia(int $id): object
    {
        return DB::table('agenda.reservas_dia')
            ->join('clientes.deportistas', 'agenda.reservas_dia.cliente_id', '=', 'clientes.deportistas.id')
            ->leftJoin('seguridad.users as clientes', 'clientes.deportistas.usuario_id', '=', 'clientes.id')
            ->leftJoin('personas.personas as personas_cliente', 'personas_cliente.id', '=', 'clientes.deportistas.persona_id')
            ->join('servicios.servicios', 'agenda.reservas_dia.servicio_id', '=', 'servicios.servicios.id')
            ->leftJoin('institucional.sedes', 'agenda.reservas_dia.sede_id', '=', 'institucional.sedes.id_sede')
            ->select('agenda.reservas_dia.*', DB::raw('COALESCE(personas_cliente.nombre_completo, clientes.name, clientes.deportistas.codigo_deportista) as cliente_nombre'), 'clientes.deportistas.codigo_deportista', 'servicios.servicios.nombre as servicio_nombre', 'institucional.sedes.nombre as sede_nombre')
            ->where('agenda.reservas_dia.id', $id)
            ->first();
    }

    public function listarReservas(array $filtros)
    {
        $query = DB::table('agenda.reservas_dia as r')
            ->join('clientes.deportistas as d', 'd.id', '=', 'r.cliente_id')
            // El cliente puede no tener usuario de app: el nombre sale de la persona.
            ->leftJoin('seguridad.users as u', 'u.id', '=', 'd.usuario_id')
            ->leftJoin('personas.personas as pc', 'pc.id', '=', 'd.persona_id')
            ->join('servicios.servicios as s', 's.id', '=', 'r.servicio_id')
            ->leftJoin('entrenamiento.entrenadores as e', 'e.id', '=', 'r.entrenador_id')
            ->leftJoin('seguridad.users as ue', 'ue.id', '=', 'e.usuario_id')
            ->leftJoin('institucional.sedes as sd', 'sd.id_sede', '=', 'r.sede_id')
            ->select(
                'r.*',
                DB::raw('COALESCE(pc.nombre_completo, u.name, d.codigo_deportista) as cliente_nombre'),
                'd.codigo_deportista',
                's.nombre as servicio_nombre',
                'ue.name as entrenador_nombre',
                'sd.nombre as sede_nombre'
            );

        if (! empty($filtros['busqueda'])) {
            $texto = '%' . mb_strtolower(trim($filtros['busqueda'])) . '%';
            $query->where(function ($q) use ($texto): void {
                $q->whereRaw("LOWER(COALESCE(pc.nombre_completo, u.name, '')) LIKE ?", [$texto])
                    ->orWhereRaw("LOWER(COALESCE(d.codigo_deportista, '')) LIKE ?", [$texto])
                    ->orWhereRaw("LOWER(COALESCE(s.nombre, '')) LIKE ?", [$texto])
                    ->orWhereRaw("LOWER(COALESCE(ue.name, '')) LIKE ?", [$texto])
                    ->orWhereRaw("LOWER(COALESCE(sd.nombre, '')) LIKE ?", [$texto]);
            });
        }

        if (! empty($filtros['fecha'])) {
            $query->whereDate('r.fecha', $filtros['fecha']);
        }

        if (! empty($filtros['sede_id'])) {
            $query->where('r.sede_id', (int) $filtros['sede_id']);
        }

        if (! empty($filtros['entrenador_id'])) {
            $query->where('r.entrenador_id', (int) $filtros['entrenador_id']);
        }

        if (! empty($filtros['estado'])) {
            $estados = array_values(array_filter((array) $filtros['estado']));
            $query->whereIn('r.estado', $estados);
        }

        // Filtros por columna (tipo Excel): listas de valores visibles.
        $columnas = [
            'cliente' => 'COALESCE(pc.nombre_completo, u.name, d.codigo_deportista)',
            'servicio' => 's.nombre',
            'entrenador' => "COALESCE(ue.name, 'Sin entrenador')",
            'sede' => "COALESCE(sd.nombre, '—')",
        ];
        foreach ($columnas as $clave => $expresion) {
            $valores = array_values(array_filter((array) ($filtros[$clave] ?? [])));
            if ($valores) {
                $query->whereIn(DB::raw($expresion), $valores);
            }
        }

        return $query
            ->orderByDesc('r.fecha')
            ->orderBy('r.hora_inicio')
            ->paginate($filtros['per_page'] ?? 5, ['*'], 'page', $filtros['page'] ?? 1);
    }

    /** Valores para los filtros por columna de la agenda de reservas. */
    public function opcionesFiltroReservas(?string $fecha = null): array
    {
        $base = fn () => DB::table('agenda.reservas_dia as r')
            ->join('clientes.deportistas as d', 'd.id', '=', 'r.cliente_id')
            ->leftJoin('seguridad.users as u', 'u.id', '=', 'd.usuario_id')
            ->leftJoin('personas.personas as pc', 'pc.id', '=', 'd.persona_id')
            ->join('servicios.servicios as s', 's.id', '=', 'r.servicio_id')
            ->leftJoin('entrenamiento.entrenadores as e', 'e.id', '=', 'r.entrenador_id')
            ->leftJoin('seguridad.users as ue', 'ue.id', '=', 'e.usuario_id')
            ->leftJoin('institucional.sedes as sd', 'sd.id_sede', '=', 'r.sede_id')
            ->when($fecha, fn ($q) => $q->whereDate('r.fecha', $fecha));
        $valores = fn (string $expresion) => $base()->selectRaw("DISTINCT {$expresion} as valor")->orderBy('valor')->pluck('valor')->filter()->values();

        return [
            'cliente' => $valores('COALESCE(pc.nombre_completo, u.name, d.codigo_deportista)'),
            'servicio' => $valores('s.nombre'),
            'entrenador' => $valores("COALESCE(ue.name, 'Sin entrenador')"),
            'sede' => $valores("COALESCE(sd.nombre, '—')"),
        ];
    }

    /** Estados que ocupan un lugar del cupo de un horario. */
    public const ESTADOS_OCUPAN_CUPO = ['RESERVADA', 'CONFIRMADA', 'ASISTIO'];

    /** Lugares ocupados de un horario en una fecha. */
    public function ocupados(int $horarioId, string $fecha, ?int $ignorarReservaId = null): int
    {
        return DB::table('agenda.reservas_dia')
            ->where('horario_id', $horarioId)
            ->whereDate('fecha', $fecha)
            ->whereIn('estado', self::ESTADOS_OCUPAN_CUPO)
            ->when($ignorarReservaId, fn ($q) => $q->where('id', '!=', $ignorarReservaId))
            ->count();
    }

    /** ¿El cliente ya tiene otra reserva que se cruza con ese horario ese día? */
    public function tieneCruce(int $clienteId, string $fecha, string $horaInicio, string $horaFin, ?int $ignorarReservaId = null): bool
    {
        return DB::table('agenda.reservas_dia')
            ->where('cliente_id', $clienteId)
            ->whereDate('fecha', $fecha)
            ->where('hora_inicio', '<', $horaFin)
            ->where('hora_fin', '>', $horaInicio)
            ->whereIn('estado', self::ESTADOS_OCUPAN_CUPO)
            ->when($ignorarReservaId, fn ($q) => $q->where('id', '!=', $ignorarReservaId))
            ->exists();
    }

    /** ¿El horario ya llegó a su capacidad en esa fecha? (sin horario no hay cupo que controlar) */
    public function cupoCompleto(?int $horarioId, string $fecha, ?int $ignorarReservaId = null): bool
    {
        if (! $horarioId) {
            return false;
        }
        $capacidad = (int) DB::table('agenda.horarios_servicio')->where('id', $horarioId)->value('capacidad');

        return $capacidad > 0 && $this->ocupados($horarioId, $fecha, $ignorarReservaId) >= $capacidad;
    }

    /**
     * Turnos (horarios de clases) de una sede para una fecha, con cupos libres y
     * entrenador. Lo usan la app (reservar) y recepción (Añadir reserva).
     */
    public function turnosDelDia(string $fecha, int $sedeId, ?int $servicioId = null): array
    {
        $dia = ['DOMINGO', 'LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO'][\Carbon\Carbon::parse($fecha)->dayOfWeek];

        return DB::table('agenda.horarios_servicio as h')
            ->join('servicios.servicios as sv', 'sv.id', '=', 'h.servicio_id')
            ->join('institucional.sedes as s', 's.id_sede', '=', 'h.sede_id')
            ->leftJoin('entrenamiento.entrenadores as en', 'en.id', '=', 'h.entrenador_id')
            ->leftJoin('seguridad.users as ue', 'ue.id', '=', 'en.usuario_id')
            ->where('h.activo', true)->whereNull('h.deleted_at')
            // Solo servicios que se reservan; los de uso libre no se ofrecen.
            ->where('sv.requiere_reserva', true)
            ->where('h.sede_id', $sedeId)->where('h.dia_semana', $dia)
            ->when($servicioId, fn ($q, $id) => $q->where('h.servicio_id', $id))
            ->orderBy('h.hora_inicio')
            ->get(['h.id', 'h.sede_id', 'h.servicio_id', 'h.hora_inicio', 'h.hora_fin', 'h.capacidad', 'h.entrenador_id',
                'sv.nombre as servicio_nombre', 's.nombre as sede_nombre',
                DB::raw("COALESCE(ue.name, CONCAT_WS(' ', ue.nombres, ue.apellidos)) as entrenador_nombre")])
            ->map(function ($i) use ($fecha): array {
                $ocupados = $this->ocupados((int) $i->id, $fecha);

                return array_merge((array) $i, [
                    'id' => (int) $i->id, 'fecha' => $fecha, 'sede_id' => (int) $i->sede_id, 'servicio_id' => (int) $i->servicio_id,
                    'capacidad' => (int) $i->capacidad, 'ocupados' => $ocupados, 'disponibles' => max(0, (int) $i->capacidad - $ocupados),
                ]);
            })
            ->all();
    }

    /** ¿El servicio de ese turno se reserva? (los de uso libre no) */
    public function turnoSeReserva(?int $horarioId): bool
    {
        if (! $horarioId) {
            return true;
        }

        return (bool) DB::table('agenda.horarios_servicio as h')->join('servicios.servicios as sv', 'sv.id', '=', 'h.servicio_id')
            ->where('h.id', $horarioId)->value('sv.requiere_reserva');
    }

    /** Estados de una reserva que sigue programada (aún no se cumple ni se cancela). */
    public const ESTADOS_PROGRAMADA = ['RESERVADA', 'CONFIRMADA'];

    /**
     * Reservas de un cliente para la app. Con $soloProgramadas, solo las de
     * hoy en adelante que siguen programadas (Mi calendario).
     */
    public function reservasDelCliente(int $clienteId, bool $soloProgramadas = false): \Illuminate\Support\Collection
    {
        return DB::table('agenda.reservas_dia as r')
            ->join('servicios.servicios as sv', 'sv.id', '=', 'r.servicio_id')
            ->leftJoin('institucional.sedes as s', 's.id_sede', '=', 'r.sede_id')
            ->where('r.cliente_id', $clienteId)
            ->when($soloProgramadas, fn ($q) => $q
                ->whereDate('r.fecha', '>=', now('America/Guayaquil')->toDateString())
                ->whereIn('r.estado', self::ESTADOS_PROGRAMADA))
            ->orderByDesc('r.fecha')->orderBy('r.hora_inicio')
            ->get(['r.id', 'r.fecha', 'r.hora_inicio', 'r.hora_fin', 'r.estado', 'r.observaciones', 'r.sede_id', 'r.cancelacion_tardia', 'sv.nombre as servicio_nombre', 's.nombre as sede_nombre'])
            ->map(function ($r): array {
                $estado = $r->estado === 'CONFIRMADA' ? 'RESERVADA' : $r->estado;

                return array_merge((array) $r, [
                    'id' => (int) $r->id, 'sede_id' => $r->sede_id ? (int) $r->sede_id : null,
                    'estado' => $estado,
                    'cancelacion_tardia' => (bool) $r->cancelacion_tardia,
                    'estado_nombre' => match ($estado) {
                        'ASISTIO' => 'Asistió', 'NO_ASISTIO' => 'No asistió',
                        'CANCELADA' => $r->cancelacion_tardia ? 'Cancelada tarde' : 'Cancelada', default => 'Pendiente',
                    },
                ]);
            });
    }
}
