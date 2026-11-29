<?php

namespace App\Services\Agenda;

use App\Services\Concerns\RegistraAuditoria;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Excepciones de horario de entrenadores (no disponible, vacaciones, cierres).
 */
class ExcepcionHorarioServicio
{
    use RegistraAuditoria;

    private const ESTADOS_RESERVA_ACTIVA = ['RESERVADA', 'CONFIRMADA', 'EN_CURSO'];

    public function listarExcepciones(array $filtros)
    {
        $query = DB::table('agenda.excepciones_horario as x')
            ->join('entrenamiento.entrenadores as e', 'e.id', '=', 'x.entrenador_id')
            ->join('seguridad.users as u', 'u.id', '=', 'e.usuario_id')
            ->join('institucional.sedes as s', 's.id_sede', '=', 'x.sede_id')
            ->select(
                'x.*',
                'u.name as entrenador_nombre',
                'e.especialidad as entrenador_especialidad',
                's.nombre as sede_nombre'
            );

        if (! empty($filtros['busqueda'])) {
            $texto = '%' . mb_strtolower(trim($filtros['busqueda'])) . '%';
            $query->where(function ($q) use ($texto): void {
                $q->whereRaw("LOWER(COALESCE(u.name, '')) LIKE ?", [$texto])
                    ->orWhereRaw("LOWER(COALESCE(s.nombre, '')) LIKE ?", [$texto])
                    ->orWhereRaw("LOWER(COALESCE(x.motivo, '')) LIKE ?", [$texto]);
            });
        }

        if (! empty($filtros['entrenador_id'])) {
            $query->where('x.entrenador_id', (int) $filtros['entrenador_id']);
        }

        if (! empty($filtros['sede_id'])) {
            $query->where('x.sede_id', (int) $filtros['sede_id']);
        }

        $this->aplicarEstado($query, 'x.activo', $filtros['estado'] ?? null);

        // Filtros por columna (tipo Excel).
        foreach (['entrenador' => 'u.name', 'sede' => 's.nombre', 'tipo' => 'x.tipo'] as $clave => $columna) {
            $valores = array_values(array_filter((array) ($filtros[$clave] ?? [])));
            if ($valores) {
                $query->whereIn($columna, $valores);
            }
        }

        return $query
            ->orderByDesc('x.fecha_inicio')
            ->orderBy('x.hora_inicio')
            ->paginate($filtros['per_page'] ?? 5, ['*'], 'page', $filtros['page'] ?? 1);
    }

    public function guardarExcepcion(array $datos, ?int $id = null): object
    {
        $fechaInicio = Carbon::parse($datos['fecha_inicio']);
        $fechaFin = Carbon::parse($datos['fecha_fin']);

        $horaInicio = $datos['hora_inicio'] ?? null;
        $horaFin = $datos['hora_fin'] ?? null;

        $reservasAfectadas = DB::table('agenda.reservas_dia')
            ->where('entrenador_id', (int) $datos['entrenador_id'])
            ->where('sede_id', (int) $datos['sede_id'])
            ->whereBetween('fecha', [$fechaInicio->toDateString(), $fechaFin->toDateString()])
            ->whereIn('estado', self::ESTADOS_RESERVA_ACTIVA)
            ->when($horaInicio && $horaFin, function ($q) use ($horaInicio, $horaFin): void {
                $q->where('hora_inicio', '<', $horaFin)
                    ->where('hora_fin', '>', $horaInicio);
            })
            ->count();

        if ($reservasAfectadas > 0) {
            throw ValidationException::withMessages([
                'fecha_inicio' => "No se puede aplicar la excepción. Existen {$reservasAfectadas} reserva(s) activa(s) dentro del rango. Reagenda o cancela esas reservas primero.",
            ]);
        }

        $antes = $id ? DB::table('agenda.excepciones_horario')->where('id', $id)->first() : null;

        $payload = [
            'entrenador_id' => (int) $datos['entrenador_id'],
            'sede_id' => (int) $datos['sede_id'],
            'fecha_inicio' => $fechaInicio->toDateString(),
            'fecha_fin' => $fechaFin->toDateString(),
            'hora_inicio' => $horaInicio,
            'hora_fin' => $horaFin,
            'tipo' => $datos['tipo'] ?? 'NO_DISPONIBLE',
            'motivo' => trim($datos['motivo']),
            'observaciones' => $datos['observaciones'] ?? null,
            'activo' => $datos['activo'] ?? true,
            'updated_at' => now(),
        ];

        if ($id) {
            DB::table('agenda.excepciones_horario')->where('id', $id)->update($payload);
            $excepcionId = $id;
        } else {
            $payload['created_at'] = now();
            $excepcionId = DB::table('agenda.excepciones_horario')->insertGetId($payload);
        }

        $despues = DB::table('agenda.excepciones_horario')->where('id', $excepcionId)->first();
        $this->auditar('gimnasio', $id ? 'ACTUALIZAR' : 'CREAR', 'agenda.excepciones_horario', $excepcionId, $antes, $despues);

        return $despues;
    }

    /** Valores para los filtros por columna de Excepciones de horario. */
    public function opcionesFiltro(): array
    {
        $base = fn () => DB::table('agenda.excepciones_horario as x')
            ->join('entrenamiento.entrenadores as e', 'e.id', '=', 'x.entrenador_id')
            ->join('seguridad.users as u', 'u.id', '=', 'e.usuario_id')
            ->join('institucional.sedes as s', 's.id_sede', '=', 'x.sede_id');

        return [
            'entrenador' => $base()->distinct()->orderBy('u.name')->pluck('u.name')->values(),
            'sede' => $base()->distinct()->orderBy('s.nombre')->pluck('s.nombre')->values(),
            'tipo' => $base()->distinct()->orderBy('x.tipo')->pluck('x.tipo')->values(),
        ];
    }

    /** Estado activo/inactivo: acepta un valor o la lista del filtro tipo Excel. */
    private function aplicarEstado($query, string $columna, mixed $valor): void
    {
        $valores = collect((array) $valor)->filter(fn ($v) => $v !== '' && $v !== null)
            ->map(fn ($v) => filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE))->filter(fn ($v) => $v !== null)->unique()->values();
        if ($valores->isNotEmpty()) {
            $query->whereIn($columna, $valores->all());
        }
    }
}
