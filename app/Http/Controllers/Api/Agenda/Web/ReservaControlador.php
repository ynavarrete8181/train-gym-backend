<?php

namespace App\Http\Controllers\Api\Agenda\Web;

use App\Http\Controllers\Controller;
use App\Services\Agenda\PoliticaReservaSemanal;
use App\Services\Agenda\ReservaSemanalServicio;
use App\Services\Agenda\ReservaServicio;
use App\Services\Configuracion\EstadoCatalogoServicio;
use App\Services\Seguridad\AlcanceOperativoService;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Reservas en recepción: agenda del día, registro, Llegó y cupo semanal.
 */
class ReservaControlador extends Controller
{
    use RespondeAgenda;

    public function __construct(
        private readonly ReservaServicio $reservas,
        private readonly EstadoCatalogoServicio $estados,
        private readonly ReservaSemanalServicio $semanal,
        private readonly AlcanceOperativoService $alcance,
    ) {
    }

    public function reservas(Request $request)
    {
        $p = $this->reservas->listarReservas($request->all());
        $semanal = app(\App\Services\Agenda\ReservaSemanalServicio::class);

        // Cupo semanal del cliente en la semana de cada reserva (lunes a domingo).
        $items = collect($p->items())->map(function ($r) use ($semanal) {
            $fecha = substr((string) $r->fecha, 0, 10);
            $m = $r->membresia_id
                ? ($semanal->membresiaVigente((int) $r->cliente_id, $fecha, null, (int) $r->membresia_id) ?? $semanal->membresiaVigente((int) $r->cliente_id, $fecha, $r->sede_id ? (int) $r->sede_id : null))
                : $semanal->membresiaVigente((int) $r->cliente_id, $fecha, $r->sede_id ? (int) $r->sede_id : null);
            $r->semana = $semanal->resumen((int) $r->cliente_id, $m, $fecha);

            return $r;
        })->all();

        return ApiResponse::exito('Reservas consultadas.', $items, [
            'pagina_actual' => $p->currentPage(),
            'por_pagina' => $p->perPage(),
            'total' => $p->total(),
            'ultima_pagina' => $p->lastPage(),
            'opciones_filtro' => $this->reservas->opcionesFiltroReservas($request->input('fecha') ?: null),
        ]);
    }

    public function reservasDia(Request $request)
    {
        $resultado = $this->reservas->listarReservasDia($request->all());
        $estados = DB::table('configuracion.estados_catalogo')
            ->where('entidad', 'RESERVA')
            ->get()
            ->keyBy('id');

        $resultado->getCollection()->transform(function ($reserva) use ($estados) {
            $estado = $reserva->estado_id ? $estados->get($reserva->estado_id) : null;
            $reserva->estado_codigo = $estado?->codigo;
            $reserva->estado_valor = $estado?->valor_interno ?? $reserva->estado;
            $reserva->estado_nombre = $estado?->nombre ?? $reserva->estado;
            $reserva->estado_color = $estado?->color;
            return $reserva;
        });

        return $this->respuestaPaginada('Reservas consultadas.', $resultado, $this->metaFiltros());
    }

    public function guardarReservaDia(Request $request, ?int $id = null)
    {
        $datos = $request->validate([
            'cliente_id' => 'required|exists:pgsql.clientes.deportistas,id',
            'servicio_id' => 'required|exists:pgsql.servicios.servicios,id',
            'horario_id' => 'nullable|exists:pgsql.agenda.horarios_servicio,id',
            'sede_id' => 'nullable|exists:pgsql.institucional.sedes,id_sede',
            'fecha' => 'required|date',
            'hora_inicio' => 'required|date_format:H:i',
            'hora_fin' => 'required|date_format:H:i|after:hora_inicio',
            'estado' => [
                'required',
                'string',
                Rule::exists('pgsql.configuracion.estados_catalogo', 'valor_interno')
                    ->where(fn ($q) => $q->where('entidad', 'RESERVA')->where('activo', true)),
            ],
            'observaciones' => 'nullable|string',
            'motivo_excepcion' => 'nullable|string|max:500',
        ]);

        $motivoExcepcion = trim((string) ($datos['motivo_excepcion'] ?? '')) ?: null;
        unset($datos['motivo_excepcion']);
        $datos = $this->estados->aplicar($datos, 'RESERVA');
        $usuarioId = (int) $request->user()->id;
        $esAdmin = $this->alcance->puedeGestionarCartera($usuarioId);

        $reserva = DB::transaction(function () use ($datos, $id, $motivoExcepcion, $usuarioId, $esAdmin): object {
            $clienteId = (int) $datos['cliente_id'];
            $this->semanal->bloquearCliente($clienteId);
            $antes = $id ? DB::table('agenda.reservas_dia')->where('id', $id)->lockForUpdate()->first() : null;
            $fecha = substr((string) $datos['fecha'], 0, 10);
            $estado = $datos['estado'];
            $cuentaAhora = in_array($estado, PoliticaReservaSemanal::ESTADOS_QUE_CUENTAN, true);
            $contabaAntes = $antes && (in_array($antes->estado, PoliticaReservaSemanal::ESTADOS_QUE_CUENTAN, true) || ($antes->estado === 'CANCELADA' && $antes->cancelacion_tardia));
            $cambiaDia = ! $antes
                || (int) $antes->cliente_id !== $clienteId
                || substr((string) $antes->fecha, 0, 10) !== $fecha
                || ! $contabaAntes;

            $cambiaTurno = ! $antes || $cambiaDia
                || (int) ($antes->horario_id ?? 0) !== (int) ($datos['horario_id'] ?? 0)
                || substr((string) $antes->hora_inicio, 0, 5) !== substr((string) $datos['hora_inicio'], 0, 5);
            $problemaCupo = null;
            if (! $antes && ! $this->reservas->turnoSeReserva(isset($datos['horario_id']) ? (int) $datos['horario_id'] : null)) {
                throw ValidationException::withMessages(['reserva' => 'Ese servicio es de uso libre (Servicios → "Requiere reserva" desactivado): no se reserva.']);
            }
            if ($cuentaAhora && $cambiaTurno) {
                if ($this->reservas->tieneCruce($clienteId, $fecha, $datos['hora_inicio'], $datos['hora_fin'], $id)) {
                    throw ValidationException::withMessages(['reserva' => 'El cliente ya tiene una reserva que se cruza con ese horario ese día.']);
                }
                if ($this->reservas->cupoCompleto(isset($datos['horario_id']) ? (int) $datos['horario_id'] : null, $fecha, $id)) {
                    $problemaCupo = 'El cupo de ese horario está completo.';
                }
            }

            if ($cuentaAhora && ($cambiaDia || $problemaCupo)) {
                $m = $this->semanal->membresiaVigente($clienteId, $fecha, isset($datos['sede_id']) ? (int) $datos['sede_id'] : null);
                $problema = $problemaCupo;
                if (! $m) {
                    $problema = trim(($problema ? $problema.' ' : '').'El cliente no tiene una membresía activa para esa fecha.');
                } else {
                    $resumen = $this->semanal->resumen($clienteId, $m, $fecha, $id);
                    if (PoliticaReservaSemanal::excedeLimite($resumen['fechas_usadas'], $fecha, $resumen['limite'])) {
                        $problema = trim(($problema ? $problema.' ' : '').$this->semanal->mensajeLimite($resumen));
                    }
                }

                if ($problema) {
                    if (! $esAdmin) {
                        throw ValidationException::withMessages(['reserva' => $problema.' Solo un administrador puede registrarla como excepción.']);
                    }
                    if (! $motivoExcepcion) {
                        throw ValidationException::withMessages(['motivo_excepcion' => $problema.' Si igual debe registrarla, escriba el motivo de la excepción.']);
                    }
                    $datos['motivo_excepcion'] = $motivoExcepcion;
                }
                $datos['membresia_id'] = $m?->id;
            }

            if (! $antes) {
                $datos['origen'] = 'RECEPCION';
            }
            // El entrenador de la reserva es el del turno, igual que en la app.
            if (! empty($datos['horario_id'])) {
                $datos['entrenador_id'] = DB::table('agenda.horarios_servicio')->where('id', $datos['horario_id'])->value('entrenador_id');
            }
            if ($estado === 'ASISTIO' && (! $antes || $antes->estado !== 'ASISTIO')) {
                $datos['asistio_at'] = now();
                $datos['marcado_por'] = $usuarioId;
            }
            if ($estado === 'CANCELADA' && $antes && in_array($antes->estado, ['RESERVADA', 'CONFIRMADA'], true)) {
                $datos['cancelacion_tardia'] = PoliticaReservaSemanal::esCancelacionTardia(
                    substr((string) $antes->fecha, 0, 10),
                    (string) $antes->hora_inicio,
                    CarbonImmutable::now('America/Guayaquil'),
                );
                $datos['cancelada_at'] = now();
                $datos['marcado_por'] = $usuarioId;
            }

            return $this->reservas->guardarReservaDia($datos, $id);
        });

        return ApiResponse::exito('Reserva guardada correctamente.', (array) $reserva, [], $id ? 200 : 201);
    }

    /** Turnos de una sede en una fecha, para "Añadir reserva" en recepción. */
    public function turnosDelDia(Request $request)
    {
        $datos = $request->validate([
            'fecha' => 'required|date',
            'sede_id' => 'required|integer|exists:pgsql.institucional.sedes,id_sede',
        ]);

        return ApiResponse::exito('Turnos consultados.', $this->reservas->turnosDelDia(substr((string) $datos['fecha'], 0, 10), (int) $datos['sede_id']));
    }

    /** Botón "Llegó" de recepción. */
    public function marcarLlegada(Request $request, int $id)
    {
        $reserva = $this->semanal->marcarLlego($id, (int) $request->user()->id);

        return ApiResponse::exito('Llegada registrada. La reserva quedó como Asistió.', (array) $reserva);
    }

    /** Contador de la semana para el formulario de recepción. */
    public function resumenSemana(Request $request)
    {
        $datos = $request->validate([
            'cliente_id' => 'required|integer|exists:pgsql.clientes.deportistas,id',
            'fecha' => 'required|date',
            'sede_id' => 'nullable|integer',
            'reserva_id' => 'nullable|integer',
        ]);
        $fecha = substr((string) $datos['fecha'], 0, 10);
        $m = $this->semanal->membresiaVigente((int) $datos['cliente_id'], $fecha, isset($datos['sede_id']) ? (int) $datos['sede_id'] : null);
        $resumen = $this->semanal->resumen((int) $datos['cliente_id'], $m, $fecha, isset($datos['reserva_id']) ? (int) $datos['reserva_id'] : null);

        return ApiResponse::exito('Resumen semanal consultado.', [
            'membresia' => $m ? [
                'id' => (int) $m->id,
                'nombre' => $m->plan_nombre,
                'modalidad' => $m->modalidad_nombre,
                'tipo_producto' => $m->tipo_producto,
            ] : null,
            'resumen' => $resumen,
            'excede' => $m ? PoliticaReservaSemanal::excedeLimite($resumen['fechas_usadas'], $fecha, $resumen['limite']) : false,
            'puede_excepcion' => $this->alcance->puedeGestionarCartera((int) $request->user()->id),
        ]);
    }
}
