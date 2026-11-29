<?php

namespace App\Http\Controllers\Api\Agenda\App;

use App\Http\Controllers\Controller;
use App\Services\Agenda\ReservaSemanalServicio;
use App\Services\Agenda\ReservaServicio;
use App\Services\Configuracion\EstadoCatalogoServicio;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MisReservasController extends Controller
{
    public function __construct(
        private readonly ReservaSemanalServicio $semanal,
        private readonly EstadoCatalogoServicio $estados,
        private readonly ReservaServicio $reservas,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $deportistaId = $this->deportistaId($request);
        $items = DB::table('agenda.reservas_dia as r')
            ->join('servicios.servicios as sv', 'sv.id', '=', 'r.servicio_id')
            ->leftJoin('institucional.sedes as s', 's.id_sede', '=', 'r.sede_id')
            ->where('r.cliente_id', $deportistaId)->orderByDesc('r.fecha')->orderBy('r.hora_inicio')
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

        return response()->json($items);
    }

    public function membresias(Request $request): JsonResponse
    {
        $fecha = $request->validate(['fecha' => 'nullable|date'])['fecha'] ?? now('America/Guayaquil')->toDateString();
        $deportistaId = $this->deportistaId($request);
        $items = DB::table('membresias.membresias as m')->join('membresias.planes as p', 'p.id', '=', 'm.plan_id')
            ->leftJoin('institucional.sedes as s', 's.id_sede', '=', 'm.sede_id')
            ->where('m.deportista_id', $deportistaId)->where('m.estado', 'ACTIVA')
            ->whereDate('m.fecha_inicio', '<=', $fecha)->whereDate('m.fecha_fin', '>=', $fecha)
            ->orderBy('s.nombre')->get(['m.id as socio_membresia_id', 'm.plan_id as membresia_id', 'm.sede_id', 'm.fecha_inicio', 'm.fecha_fin', 'm.precio_aplicado', 'p.nombre as membresia_nombre', 'p.tipo_producto', 's.nombre as sede_nombre'])
            ->map(fn ($i): array => array_merge((array) $i, [
                'socio_membresia_id' => (int) $i->socio_membresia_id, 'membresia_id' => (int) $i->membresia_id,
                'sede_id' => $i->sede_id ? (int) $i->sede_id : null, 'precio_aplicado' => (float) $i->precio_aplicado,
                'es_pase_diario' => $i->tipo_producto === 'PASE_DIARIO',
                // Cupo semanal (lunes a domingo) de la semana de la fecha consultada.
                'semana' => $this->semanal->resumen(
                    $deportistaId,
                    $this->semanal->membresiaVigente($deportistaId, $fecha, null, (int) $i->socio_membresia_id),
                    $fecha,
                ),
            ]));

        return response()->json($items);
    }

    public function disponibilidad(Request $request): JsonResponse
    {
        $datos = $request->validate(['fecha' => 'required|date', 'sede_id' => 'required|integer', 'servicio_id' => 'nullable|integer']);
        $this->deportistaId($request);

        return response()->json($this->reservas->turnosDelDia($datos['fecha'], (int) $datos['sede_id'], isset($datos['servicio_id']) ? (int) $datos['servicio_id'] : null));
    }

    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate(['horario_id' => 'required|integer', 'socio_membresia_id' => 'required|integer', 'fecha' => 'required|date|after_or_equal:'.now('America/Guayaquil')->toDateString()]);
        $deportistaId = $this->deportistaId($request);

        $id = DB::transaction(function () use ($datos, $deportistaId): int {
            $this->semanal->bloquearCliente($deportistaId);
            $m = $this->semanal->membresiaVigente($deportistaId, $datos['fecha'], null, (int) $datos['socio_membresia_id']);
            $h = DB::table('agenda.horarios_servicio')->where('id', $datos['horario_id'])->where('activo', true)->first();
            if (! $m || ! $h || (int) $m->sede_id !== (int) $h->sede_id) {
                throw ValidationException::withMessages(['reserva' => 'La membresía y el horario no son compatibles.']);
            }
            if (! $this->reservas->turnoSeReserva((int) $h->id)) {
                throw ValidationException::withMessages(['reserva' => 'Este servicio es de uso libre: no necesita reserva.']);
            }
            $existe = $this->reservas->tieneCruce($deportistaId, $datos['fecha'], (string) $h->hora_inicio, (string) $h->hora_fin);
            if ($existe || $this->reservas->cupoCompleto((int) $h->id, $datos['fecha'])) {
                throw ValidationException::withMessages(['reserva' => $existe ? 'Ya tienes una reserva en ese horario.' : 'El cupo está completo.']);
            }
            $this->semanal->validarCupo($deportistaId, $m, $datos['fecha']);

            return DB::table('agenda.reservas_dia')->insertGetId(['cliente_id' => $deportistaId, 'membresia_id' => $m->id, 'servicio_id' => $h->servicio_id, 'horario_id' => $h->id, 'entrenador_id' => $h->entrenador_id, 'sede_id' => $h->sede_id, 'fecha' => $datos['fecha'], 'hora_inicio' => $h->hora_inicio, 'hora_fin' => $h->hora_fin, 'estado' => 'RESERVADA', 'estado_id' => $this->estados->idPorValor('RESERVA', 'RESERVADA'), 'origen' => 'APP', 'observaciones' => 'Reserva creada desde la app.', 'created_at' => now(), 'updated_at' => now()]);
        });

        return response()->json(['message' => 'Reserva creada correctamente.', 'data' => ['id' => $id]], 201);
    }

    public function cancelar(Request $request, int $id): JsonResponse
    {
        $motivo = $request->validate(['motivo' => 'nullable|string|max:500'])['motivo'] ?? 'Cancelada desde app';
        $resultado = $this->semanal->cancelar($id, $this->deportistaId($request), $motivo, (int) $request->user()->id);

        return response()->json(['message' => $resultado['mensaje'], 'data' => ['id' => $id, 'estado' => 'CANCELADA', 'cancelacion_tardia' => $resultado['tardia']]]);
    }

    private function deportistaId(Request $request): int
    {
        $id = DB::table('clientes.deportistas')->where('usuario_id', $request->user()->id)->value('id');
        abort_unless($id, 403, 'La cuenta no tiene un deportista vinculado.');

        return (int) $id;
    }
}
