<?php

namespace App\Services\Agenda;

use App\Services\Concerns\RegistraAuditoria;
use App\Services\Configuracion\EstadoCatalogoServicio;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cupo semanal de reservas, cancelación tardía, llegada y "No asistió".
 * Las reglas de fechas viven en PoliticaReservaSemanal.
 */
class ReservaSemanalServicio
{
    use RegistraAuditoria;

    private const ZONA = 'America/Guayaquil';

    /** Una entrada cuenta para la reserva si ocurre hasta 60 min antes de su inicio. */
    private const MINUTOS_ENTRADA_ANTICIPADA = 60;

    public function __construct(private readonly EstadoCatalogoServicio $estados)
    {
    }

    public function ahora(): CarbonImmutable
    {
        return CarbonImmutable::now(self::ZONA);
    }

    /**
     * Membresía ACTIVA del cliente vigente en $fecha, con su límite semanal.
     * Si se pasa $membresiaId, solo esa. Si se pasa $sedeId, prefiere la de esa sede.
     */
    public function membresiaVigente(int $clienteId, string $fecha, ?int $sedeId = null, ?int $membresiaId = null): ?object
    {
        $m = DB::table('membresias.membresias as m')
            ->join('membresias.planes as p', 'p.id', '=', 'm.plan_id')
            ->leftJoin('membresias.plan_modalidades as md', 'md.id', '=', 'm.modalidad_id')
            ->where('m.deportista_id', $clienteId)
            ->where('m.estado', 'ACTIVA')
            ->whereDate('m.fecha_inicio', '<=', $fecha)
            ->whereDate('m.fecha_fin', '>=', $fecha)
            ->when($membresiaId, fn ($q) => $q->where('m.id', $membresiaId))
            ->when($sedeId, fn ($q) => $q->orderByRaw('CASE WHEN m.sede_id = ? THEN 0 ELSE 1 END', [$sedeId]))
            ->orderByRaw("CASE WHEN p.tipo_producto = 'MEMBRESIA' THEN 0 ELSE 1 END")
            ->orderByDesc('m.fecha_fin')
            ->first([
                'm.id', 'm.sede_id', 'm.fecha_inicio', 'm.fecha_fin', 'p.nombre as plan_nombre', 'p.tipo_producto',
                'md.nombre as modalidad_nombre', 'md.dias_por_semana', 'md.uso_ilimitado',
            ]);

        if ($m) {
            $m->limite_dias = PoliticaReservaSemanal::limiteDias(
                $m->tipo_producto,
                $m->dias_por_semana !== null ? (int) $m->dias_por_semana : null,
                $m->uso_ilimitado !== null ? (bool) $m->uso_ilimitado : null,
            );
        }

        return $m;
    }

    /** Días ya ocupados por el cliente en la semana de $fecha. */
    public function resumen(int $clienteId, ?object $membresia, string $fecha, ?int $ignorarReservaId = null): array
    {
        [$inicio, $fin] = PoliticaReservaSemanal::semana($fecha);
        $limite = $membresia?->limite_dias ?? null;

        $fechas = DB::table('agenda.reservas_dia')
            ->where('cliente_id', $clienteId)
            ->whereBetween('fecha', [$inicio, $fin])
            ->when($ignorarReservaId, fn ($q) => $q->where('id', '!=', $ignorarReservaId))
            ->where(function ($q): void {
                $q->whereIn('estado', PoliticaReservaSemanal::ESTADOS_QUE_CUENTAN)
                    ->orWhere(fn ($c) => $c->where('estado', 'CANCELADA')->where('cancelacion_tardia', true));
            })
            ->distinct()
            ->orderBy('fecha')
            ->pluck('fecha')
            ->map(fn ($f) => substr((string) $f, 0, 10))
            ->unique()
            ->values()
            ->all();

        $usados = count($fechas);

        return [
            'semana_inicio' => $inicio,
            'semana_fin' => $fin,
            'limite' => $limite,
            'ilimitado' => $limite === null,
            'dias_usados' => $usados,
            'restantes' => $limite === null ? null : max(0, $limite - $usados),
            'fechas_usadas' => $fechas,
            'texto' => $this->textoResumen($limite, $usados, $inicio, $fin),
        ];
    }

    /** Lanza error si reservar en $fecha supera el límite semanal. */
    public function validarCupo(int $clienteId, ?object $membresia, string $fecha, ?int $ignorarReservaId = null, string $campo = 'reserva'): void
    {
        $resumen = $this->resumen($clienteId, $membresia, $fecha, $ignorarReservaId);
        if (PoliticaReservaSemanal::excedeLimite($resumen['fechas_usadas'], $fecha, $resumen['limite'])) {
            throw ValidationException::withMessages([$campo => $this->mensajeLimite($resumen)]);
        }
    }

    public function mensajeLimite(array $resumen): string
    {
        $dias = $resumen['limite'] === 1 ? '1 día' : "{$resumen['limite']} días";

        return "Ya reservó sus {$dias} de la semana del {$this->dm($resumen['semana_inicio'])} al {$this->dm($resumen['semana_fin'])}. "
            .'Cancele una reserva de esa semana o elija otra semana.';
    }

    /** Bloquea la fila del cliente para que dos reservas simultáneas no pasen el límite. */
    public function bloquearCliente(int $clienteId): void
    {
        DB::table('clientes.deportistas')->where('id', $clienteId)->lockForUpdate()->first(['id']);
    }

    /**
     * Cancela una reserva vigente. Con menos de 2 horas de anticipación queda
     * como cancelación tardía y el día sigue contando como usado.
     *
     * @return array{tardia: bool, mensaje: string}
     */
    public function cancelar(int $reservaId, ?int $clienteId, string $motivo, ?int $usuarioId = null): array
    {
        return DB::transaction(function () use ($reservaId, $clienteId, $motivo, $usuarioId): array {
            $reserva = DB::table('agenda.reservas_dia')
                ->where('id', $reservaId)
                ->when($clienteId, fn ($q) => $q->where('cliente_id', $clienteId))
                ->lockForUpdate()
                ->first();

            if (! $reserva || ! in_array($reserva->estado, ['RESERVADA', 'CONFIRMADA'], true)) {
                throw ValidationException::withMessages(['reserva' => 'La reserva no existe o ya no se puede cancelar.']);
            }

            $tardia = PoliticaReservaSemanal::esCancelacionTardia(substr((string) $reserva->fecha, 0, 10), (string) $reserva->hora_inicio, $this->ahora());
            DB::table('agenda.reservas_dia')->where('id', $reservaId)->update([
                'estado' => 'CANCELADA',
                'estado_id' => $this->estados->idPorValor('RESERVA', 'CANCELADA'),
                'cancelacion_tardia' => $tardia,
                'cancelada_at' => now(),
                'marcado_por' => $usuarioId,
                'observaciones' => $motivo,
                'updated_at' => now(),
            ]);

            $despues = DB::table('agenda.reservas_dia')->where('id', $reservaId)->first();
            $this->auditar('gimnasio', 'CANCELAR', 'agenda.reservas_dia', $reservaId, $reserva, $despues, $tardia ? 'Cancelación tardía: el día cuenta como usado.' : 'Cancelación a tiempo.');

            return [
                'tardia' => $tardia,
                'mensaje' => $tardia
                    ? 'Reserva cancelada. Como faltaban menos de '.PoliticaReservaSemanal::HORAS_CANCELACION.' horas, este día cuenta como usado en su semana.'
                    : 'Reserva cancelada correctamente. Recuperó ese día para usarlo en otro día de la semana.',
            ];
        });
    }

    /**
     * Botón "Llegó" de recepción: marca ASISTIO y registra el acceso del día
     * (si ya entró por QR, reutiliza esa asistencia).
     */
    public function marcarLlego(int $reservaId, int $usuarioId): object
    {
        return DB::transaction(function () use ($reservaId, $usuarioId): object {
            $reserva = DB::table('agenda.reservas_dia')->where('id', $reservaId)->lockForUpdate()->first();
            if (! $reserva) {
                throw ValidationException::withMessages(['reserva' => 'La reserva no existe.']);
            }
            if ($reserva->estado === 'ASISTIO') {
                throw ValidationException::withMessages(['reserva' => 'La llegada ya estaba registrada.']);
            }
            if (! in_array($reserva->estado, ['RESERVADA', 'CONFIRMADA', 'NO_ASISTIO'], true)) {
                throw ValidationException::withMessages(['reserva' => 'Una reserva cancelada no se puede marcar como llegada.']);
            }
            $hoy = $this->ahora()->toDateString();
            if (substr((string) $reserva->fecha, 0, 10) !== $hoy) {
                throw ValidationException::withMessages(['reserva' => 'La llegada solo se marca el mismo día de la reserva.']);
            }

            $asistenciaId = DB::table('acceso.asistencias')
                ->where('cliente_id', $reserva->cliente_id)
                ->whereDate('fecha_hora', $hoy)
                ->where('tipo', 'INGRESO')
                ->where('estado', 'VALIDA')
                ->orderBy('fecha_hora')
                ->value('id');

            if (! $asistenciaId) {
                $asistenciaId = DB::table('acceso.asistencias')->insertGetId([
                    'cliente_id' => $reserva->cliente_id,
                    'membresia_id' => $reserva->membresia_id
                        ?? $this->membresiaVigente((int) $reserva->cliente_id, $hoy, $reserva->sede_id ? (int) $reserva->sede_id : null)?->id,
                    'sede_id' => $reserva->sede_id,
                    'tipo' => 'INGRESO',
                    'metodo' => 'RECEPCION',
                    'estado' => 'VALIDA',
                    'fecha_hora' => now(),
                    'observaciones' => "Llegada marcada en recepción (reserva #{$reservaId}).",
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $this->marcarAsistio($reserva, (int) $asistenciaId, $usuarioId);
            $despues = DB::table('agenda.reservas_dia')->where('id', $reservaId)->first();
            $this->auditar('gimnasio', 'MARCAR_LLEGADA', 'agenda.reservas_dia', $reservaId, $reserva, $despues, 'Llegada marcada en recepción.');

            return $despues;
        });
    }

    /**
     * Un acceso permitido (QR, torniquete, facial) marca ASISTIO la reserva del
     * día que corresponde a esa hora. Devuelve el id de la reserva o null.
     */
    public function vincularAcceso(int $clienteId, int $asistenciaId, ?int $sedeId, ?CarbonImmutable $momento = null): ?int
    {
        $momento ??= $this->ahora();
        $hora = $momento->format('H:i:s');
        $limiteAnticipado = $momento->addMinutes(self::MINUTOS_ENTRADA_ANTICIPADA)->format('H:i:s');

        $reserva = DB::table('agenda.reservas_dia')
            ->where('cliente_id', $clienteId)
            ->whereDate('fecha', $momento->toDateString())
            ->whereIn('estado', ['RESERVADA', 'CONFIRMADA', 'NO_ASISTIO'])
            ->when($sedeId, fn ($q) => $q->where(fn ($s) => $s->whereNull('sede_id')->orWhere('sede_id', $sedeId)))
            ->where('hora_inicio', '<=', $limiteAnticipado)
            ->where('hora_fin', '>=', $hora)
            ->orderBy('hora_inicio')
            ->lockForUpdate()
            ->first();

        if (! $reserva) {
            return null;
        }

        $this->marcarAsistio($reserva, $asistenciaId, null);
        $this->auditar('gimnasio', 'MARCAR_LLEGADA', 'agenda.reservas_dia', $reserva->id, $reserva, null, 'Llegada registrada por el control de acceso.');

        return (int) $reserva->id;
    }

    /**
     * Pasa a NO_ASISTIO las reservas sin llegada 30 min después de su inicio.
     * Si el cliente sí entró (QR/recepción) en el horario, la marca ASISTIO.
     */
    public function procesarNoAsistidas(?CarbonImmutable $ahora = null): array
    {
        $ahora ??= $this->ahora();
        $resultado = ['revisadas' => 0, 'no_asistio' => 0, 'asistio' => 0];

        $candidatas = DB::table('agenda.reservas_dia')
            ->whereIn('estado', ['RESERVADA', 'CONFIRMADA'])
            ->whereDate('fecha', '<=', $ahora->toDateString())
            // Solo hoy y ayer: el histórico anterior a este control no se toca.
            ->whereDate('fecha', '>=', $ahora->subDay()->toDateString())
            ->orderBy('fecha')
            ->orderBy('hora_inicio')
            ->get();

        foreach ($candidatas as $reserva) {
            $fecha = substr((string) $reserva->fecha, 0, 10);
            if (! PoliticaReservaSemanal::debeMarcarNoAsistio($fecha, (string) $reserva->hora_inicio, $ahora)) {
                continue;
            }
            $resultado['revisadas']++;

            DB::transaction(function () use ($reserva, $fecha, &$resultado): void {
                $actual = DB::table('agenda.reservas_dia')->where('id', $reserva->id)->lockForUpdate()->first();
                if (! $actual || ! in_array($actual->estado, ['RESERVADA', 'CONFIRMADA'], true)) {
                    return;
                }

                $desde = CarbonImmutable::parse($fecha.' '.$actual->hora_inicio, self::ZONA)->subMinutes(self::MINUTOS_ENTRADA_ANTICIPADA);
                $hasta = CarbonImmutable::parse($fecha.' '.$actual->hora_fin, self::ZONA);
                $asistenciaId = DB::table('acceso.asistencias')
                    ->where('cliente_id', $actual->cliente_id)
                    ->where('tipo', 'INGRESO')
                    ->where('estado', 'VALIDA')
                    ->whereBetween('fecha_hora', [$desde->toDateTimeString(), $hasta->toDateTimeString()])
                    ->orderBy('fecha_hora')
                    ->value('id');

                if ($asistenciaId) {
                    $this->marcarAsistio($actual, (int) $asistenciaId, null);
                    $resultado['asistio']++;

                    return;
                }

                DB::table('agenda.reservas_dia')->where('id', $actual->id)->update([
                    'estado' => 'NO_ASISTIO',
                    'estado_id' => $this->estados->idPorValor('RESERVA', 'NO_ASISTIO'),
                    'updated_at' => now(),
                ]);
                $resultado['no_asistio']++;
            });
        }

        return $resultado;
    }

    private function marcarAsistio(object $reserva, int $asistenciaId, ?int $usuarioId): void
    {
        DB::table('agenda.reservas_dia')->where('id', $reserva->id)->update([
            'estado' => 'ASISTIO',
            'estado_id' => $this->estados->idPorValor('RESERVA', 'ASISTIO'),
            'asistio_at' => now(),
            'asistencia_id' => $asistenciaId,
            'marcado_por' => $usuarioId,
            'updated_at' => now(),
        ]);
    }

    private function textoResumen(?int $limite, int $usados, string $inicio, string $fin): string
    {
        $semana = "semana del {$this->dm($inicio)} al {$this->dm($fin)}";
        if ($limite === null) {
            return "Sin límite de días · {$usados} reservado(s) en la {$semana}";
        }
        $restantes = max(0, $limite - $usados);

        return "{$usados} de {$limite} días usados · le quedan {$restantes} en la {$semana}";
    }

    private function dm(string $fecha): string
    {
        return CarbonImmutable::parse($fecha)->format('d/m');
    }
}
