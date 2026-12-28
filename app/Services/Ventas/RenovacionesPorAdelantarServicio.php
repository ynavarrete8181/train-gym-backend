<?php

namespace App\Services\Ventas;

use App\Services\Membresias\DescuentoDeportistaServicio;
use App\Services\Membresias\EmisionCuotasServicio;
use App\Services\Seguridad\AlcanceOperativoService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Renovaciones programadas que todavía no empiezan y se pueden cobrar hoy junto con
 * otras cuentas (Cobro conjunto). Listarlas no crea nada: la venta se emite solo al
 * confirmar el cobro, con las reglas de EmisionCuotasServicio::emitirAnticipada.
 */
class RenovacionesPorAdelantarServicio
{
    public function __construct(
        private readonly TurnoCajaServicio $turnos,
        private readonly AlcanceOperativoService $alcance,
        private readonly DescuentoDeportistaServicio $descuentos,
        private readonly EmisionCuotasServicio $emision,
    ) {
    }

    /** Mismos campos que una cuenta abierta, para mostrarlas en la misma lista. */
    public function listar(int $usuarioId): array
    {
        $sedes = $this->sedes($usuarioId);
        if (! $sedes) {
            return [];
        }

        return DB::table('membresias.membresia_cuotas as c')
            ->join('membresias.membresia_periodos as mp', 'mp.id', '=', 'c.periodo_id')
            ->join('membresias.membresias as m', 'm.id', '=', 'c.membresia_id')
            ->join('membresias.planes as p', 'p.id', '=', 'm.plan_id')
            ->join('clientes.deportistas as d', 'd.id', '=', 'm.deportista_id')
            ->join('personas.personas as persona', 'persona.id', '=', 'd.persona_id')
            ->leftJoin('institucional.sedes as s', 's.id_sede', '=', 'm.sede_id')
            ->where('m.estado', 'ACTIVA')
            ->where('c.estado', 'PROGRAMADA')->whereNull('c.venta_id')
            ->where('mp.estado', 'PROGRAMADO')->whereNull('mp.venta_id')
            ->where('mp.fecha_inicio', '>', now('America/Guayaquil')->toDateString())
            // Solo el período que sigue: no se adelanta uno posterior dejando otro sin cobrar.
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('membresias.membresia_cuotas as previa')
                ->whereColumn('previa.membresia_id', 'c.membresia_id')->where('previa.estado', 'PROGRAMADA')
                ->whereColumn('previa.numero_cuota', '<', 'c.numero_cuota'))
            // Con una cuota anterior sin pagar, primero se cobra la deuda.
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('ventas.ventas as v')
                ->whereColumn('v.membresia_id', 'm.id')->whereIn('v.estado', ['PENDIENTE', 'PARCIAL']))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('membresias.membresia_suspensiones as su')
                ->whereColumn('su.membresia_id', 'm.id')->where('su.tipo', 'FACTURACION')->where('su.estado', 'VIGENTE'))
            ->where(fn ($q) => $q->whereIn('m.sede_id', $sedes)
                ->orWhereExists(fn ($ms) => $ms->selectRaw('1')->from('membresias.membresia_sedes as ms')
                    ->whereColumn('ms.membresia_id', 'm.id')->where('ms.activo', true)->whereIn('ms.sede_id', $sedes)))
            ->orderBy('persona.nombre_completo')->orderBy('c.id')
            ->get(['c.id as cuota_id', 'c.monto', 'mp.fecha_inicio as periodo_fecha_inicio', 'mp.fecha_fin as periodo_fecha_fin',
                'm.id as membresia_id', 'm.codigo_contrato as membresia_codigo', 'm.deportista_id as cliente_id', 'm.plan_id', 'm.modalidad_id', 'm.sede_id',
                'p.nombre as plan_nombre', 's.nombre as sede_nombre', 'd.codigo_deportista', 'd.persona_id as cliente_persona_id',
                DB::raw('TRIM(persona.nombre_completo) as cliente_nombre'), 'persona.identificacion as cliente_identificacion'])
            ->map(function (object $r): array {
                // El mismo cálculo que hará la emisión: descuento vigente al inicio del período.
                $beneficio = $this->descuentos->resolver((int) $r->cliente_id, (int) $r->plan_id,
                    $r->modalidad_id ? (int) $r->modalidad_id : null, substr((string) $r->periodo_fecha_inicio, 0, 10),
                    (float) $r->monto, $r->sede_id ? (int) $r->sede_id : null);
                $total = round((float) $r->monto - round((float) $beneficio['importe_descuento'], 2), 2);

                return [
                    'id' => 'adelanto-' . $r->cuota_id,
                    'cuota_id' => (int) $r->cuota_id,
                    'por_adelantado' => true,
                    'numero' => 'Adelanto ' . $r->membresia_codigo,
                    'estado' => 'POR_ADELANTAR',
                    'total' => $total,
                    'saldo_pendiente' => $total,
                    'cliente_id' => (int) $r->cliente_id,
                    'cliente_persona_id' => (int) $r->cliente_persona_id,
                    'cliente_nombre' => $r->cliente_nombre,
                    'cliente_identificacion' => $r->cliente_identificacion,
                    'codigo_deportista' => $r->codigo_deportista,
                    'membresia_id' => (int) $r->membresia_id,
                    'membresia_codigo' => $r->membresia_codigo,
                    'plan_nombre' => $r->plan_nombre,
                    'sede_nombre' => $r->sede_nombre,
                    'periodo_fecha_inicio' => substr((string) $r->periodo_fecha_inicio, 0, 10),
                    'periodo_fecha_fin' => substr((string) $r->periodo_fecha_fin, 0, 10),
                ];
            })
            // Una cuota cubierta por completo con descuento no tiene nada que cobrar.
            ->filter(fn (array $r): bool => $r['total'] > 0)
            ->values()->all();
    }

    /**
     * Emite las ventas de las cuotas elegidas. Debe llamarse dentro de la transacción
     * del cobro: si el pago falla, no queda ninguna cuenta creada.
     *
     * @return Collection<int, int> ids de las ventas emitidas
     */
    public function emitir(array $cuotaIds, int $usuarioId): Collection
    {
        $permitidas = collect($this->listar($usuarioId))->pluck('cuota_id');
        $ids = collect($cuotaIds)->map(fn ($id): int => (int) $id)->unique()->sort()->values();
        if ($ids->diff($permitidas)->isNotEmpty()) {
            throw ValidationException::withMessages(['cuota_ids' => 'Una renovación por adelantado ya no está disponible: puede que ya tenga su cuenta o una deuda anterior. Vuelve a abrir el cobro.']);
        }

        return $ids->map(fn (int $id): int => $this->emision->emitirAnticipada($id, $usuarioId));
    }

    private function sedes(int $usuarioId): array
    {
        if ($this->alcance->puedeGestionarCartera($usuarioId)) {
            return $this->alcance->sedesPermitidas($usuarioId, 'maneja_caja');
        }
        $turno = $this->turnos->turnoAbiertoUsuario($usuarioId);

        return $turno ? [(int) $turno->sede_id] : [];
    }
}
