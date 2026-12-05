<?php

namespace App\Services\Membresias;

use App\Services\CuentasCobrar\CarteraServicio;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Emite las ventas de cuotas programadas sin duplicarlas.
 * Reutiliza Ventas/Cartera; no registra pagos ni emite facturas fiscales.
 */
class EmisionCuotasServicio
{
    public function __construct(
        private readonly CarteraServicio $cartera,
        private readonly DescuentoDeportistaServicio $descuentos,
    ) {
    }

    public function procesar(?string $fecha = null): array
    {
        $hoy = Carbon::parse($fecha ?: now('America/Guayaquil')->toDateString())->toDateString();
        $ids = DB::table('membresias.membresia_cuotas')
            ->where('estado', 'PROGRAMADA')
            ->where('fecha_programada_emision', '<=', $hoy)
            ->orderBy('id')->pluck('id');

        $emitidas = 0;
        $omitidas = 0;

        foreach ($ids as $id) {
            $ventaId = DB::transaction(fn (): ?int => $this->emitirCuota((int) $id, $hoy));
            $ventaId ? $emitidas++ : $omitidas++;
        }

        return ['cuotas_procesadas' => $ids->count(), 'cuotas_emitidas' => $emitidas, 'cuotas_omitidas' => $omitidas];
    }

    /** Emite ahora una cuota cuya fecha de emisión ya llegó, como lo haría el proceso diario. */
    public function emitirPorFecha(int $cuotaId): ?int
    {
        $hoy = now('America/Guayaquil')->toDateString();

        return DB::transaction(fn (): ?int => $this->emitirCuota($cuotaId, $hoy));
    }

    /**
     * Cobro anticipado: emite ya la venta de la cuota de un período que todavía
     * no empieza, para cobrarla el día que el cliente paga. La venta vence en la
     * fecha de la cuota (no figura vencida) y el período sigue PROGRAMADO hasta
     * su inicio; si está pagado, el proceso diario lo activa ese día.
     */
    public function emitirAnticipada(int $cuotaId, ?int $usuarioId): int
    {
        $hoy = now('America/Guayaquil')->toDateString();

        return DB::transaction(function () use ($cuotaId, $hoy, $usuarioId): int {
            $cuota = DB::table('membresias.membresia_cuotas')->where('id', $cuotaId)->first();
            $periodo = $cuota?->periodo_id ? DB::table('membresias.membresia_periodos')->where('id', $cuota->periodo_id)->first() : null;
            $membresia = $cuota ? DB::table('membresias.membresias')->where('id', $cuota->membresia_id)->first() : null;
            if (! $cuota || ! $periodo || ! $membresia) {
                throw ValidationException::withMessages(['periodo' => 'No se encontró la cuota de esta renovación.']);
            }
            if ($cuota->estado !== 'PROGRAMADA' || $cuota->venta_id || $periodo->venta_id) {
                throw ValidationException::withMessages(['periodo' => 'Esta renovación ya tiene su venta: cóbrala en Ventas.']);
            }
            if (substr((string) $periodo->fecha_inicio, 0, 10) <= $hoy) {
                throw ValidationException::withMessages(['periodo' => 'El período ya empezó: su venta se emite con el proceso diario.']);
            }
            if ($membresia->estado !== 'ACTIVA') {
                throw ValidationException::withMessages(['periodo' => 'Solo se cobra por adelantado una membresía activa.']);
            }

            $ventaId = $this->emitirCuota($cuotaId, $hoy, $usuarioId ?? 0);
            if (! $ventaId) {
                throw ValidationException::withMessages(['periodo' => 'No se pudo emitir la venta de esta renovación (revisa congelaciones o suspensiones vigentes).']);
            }

            $venta = DB::table('ventas.ventas')->where('id', $ventaId)->first();
            DB::table('membresias.membresia_movimientos')->insert([
                'membresia_id' => $membresia->id, 'tipo' => 'COBRO_ANTICIPADO', 'estado' => 'CONFIRMADO',
                'fecha_efectiva' => $hoy,
                'motivo' => sprintf('Venta %s emitida por adelantado para el período %d (%s al %s), por $%s. Vence el %s.',
                    $venta->numero, $periodo->numero_periodo,
                    Carbon::parse($periodo->fecha_inicio)->format('d/m/Y'), Carbon::parse($periodo->fecha_fin)->format('d/m/Y'),
                    number_format((float) $venta->total, 2), Carbon::parse($cuota->fecha_vencimiento)->format('d/m/Y')),
                'usuario_id' => $usuarioId, 'autorizado_por' => $usuarioId,
                'detalle' => json_encode(['venta_id' => $ventaId, 'numero' => $venta->numero, 'periodo_id' => (int) $periodo->id,
                    'numero_periodo' => (int) $periodo->numero_periodo, 'total' => (float) $venta->total], JSON_UNESCAPED_UNICODE),
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return $ventaId;
        });
    }

    /**
     * Emite la venta de una cuota. Devuelve el id de la venta o null si no
     * corresponde emitirla. Con $usuarioAnticipado (cobro anticipado) no exige
     * que llegue la fecha de emisión y el período conserva su estado.
     */
    private function emitirCuota(int $id, string $hoy, ?int $usuarioAnticipado = null): ?int
    {
        $anticipada = $usuarioAnticipado !== null;
        // Bloquear siempre contrato ANTES de cuota, igual que el servicio
        // de congelación. Evita carreras y bloqueos inversos con finanzas.
        $referencia = DB::table('membresias.membresia_cuotas')->where('id', $id)
            ->first(['membresia_id']);
        if (! $referencia) {
            return null;
        }
        $membresia = DB::table('membresias.membresias')
            ->where('id', $referencia->membresia_id)->lockForUpdate()->first();
        $cuota = DB::table('membresias.membresia_cuotas')
            ->where('id', $id)->lockForUpdate()->first();

        // Un freeze/reactivación puede haber movido fechas después de
        // seleccionar IDs; nunca emitir por la fecha antigua.
        if (! $cuota || $cuota->estado !== 'PROGRAMADA' || $cuota->venta_id
            || (! $anticipada && $cuota->fecha_programada_emision > $hoy)) {
            return null;
        }

        if (! $membresia || (int) $cuota->membresia_id !== (int) $membresia->id
            || in_array($membresia->estado, ['CANCELADA', 'VENCIDA'], true)) {
            return null;
        }

        // Una suspensión financiera VIGENTE bloquea la emisión incluso
        // cuando el estado del contrato todavía figure como ACTIVA.
        $suspensionFinanciera = DB::table('membresias.membresia_suspensiones')
            ->where('membresia_id', $membresia->id)
            ->where('tipo', 'FACTURACION')
            ->where('estado', 'VIGENTE')
            ->exists();
        if ($suspensionFinanciera) {
            return null;
        }

        // TIEMPO conserva el calendario pactado. No emitir contra una
        // congelación heredada sin suspensión VIGENTE trazable.
        if ($membresia->estado === 'CONGELADA'
            && ! DB::table('membresias.membresia_suspensiones')
                ->where('membresia_id', $membresia->id)
                ->where('tipo', 'TIEMPO')
                ->where('estado', 'VIGENTE')
                ->exists()) {
            return null;
        }

        $plan = DB::table('membresias.planes')->where('id', $membresia->plan_id)->first();
        $periodo = $cuota->periodo_id
            ? DB::table('membresias.membresia_periodos')->where('id', $cuota->periodo_id)->first()
            : null;

        if (! $plan || ! $periodo || $periodo->venta_id !== null) {
            return null;
        }

        // Scheduler sin usuario interactivo: inserción de SISTEMA
        // (igual que el cobro programado heredado), sin suplantar un cajero.
        $estadoId = DB::table('configuracion.estados_catalogo')
            ->where('entidad', 'VENTA')->where('valor_interno', 'PENDIENTE')
            ->where('activo', true)->value('id');
        // La cuota se emite con el descuento vigente al inicio de su período.
        $beneficio = $this->descuentos->resolver(
            (int) $membresia->deportista_id, (int) $membresia->plan_id,
            $membresia->modalidad_id ? (int) $membresia->modalidad_id : null,
            substr((string) $periodo->fecha_inicio, 0, 10), (float) $cuota->monto,
            $membresia->sede_id ? (int) $membresia->sede_id : null
        );
        $importeDescuento = round((float) $beneficio['importe_descuento'], 2);
        $totalCuota = round((float) $cuota->monto - $importeDescuento, 2);
        // Una cuota anulada y vuelta a programar (congelación sin uso) conserva su
        // venta anterior: la nueva lleva sufijo para no repetir el número.
        $sufijo = '';
        for ($n = 2; DB::table('ventas.ventas')->where('numero', 'VENTA-CUOTA-' . $cuota->id . $sufijo)->exists()
            || DB::table('ventas.comprobantes')->where('numero', 'COMP-CUOTA-' . $cuota->id . $sufijo)->exists(); $n++) {
            $sufijo = '-' . $n;
        }
        $numeroVenta = 'VENTA-CUOTA-' . $cuota->id . $sufijo;
        $ventaId = DB::table('ventas.ventas')->insertGetId([
            'cliente_id' => $membresia->deportista_id,
            'membresia_id' => $membresia->id,
            'caja_id' => null,
            'usuario_id' => $anticipada && $usuarioAnticipado ? $usuarioAnticipado : null,
            'responsable_comercial_id' => null,
            'numero' => $numeroVenta,
            'origen_tipo' => 'MEMBRESIA_CUOTA_PROGRAMADA',
            'origen_id' => $cuota->id,
            'generado_por_tipo' => $anticipada ? 'USUARIO' : 'SISTEMA',
            'tipo_venta' => 'MEMBRESIA',
            'concepto' => $plan->nombre . ' - ' . $membresia->codigo_contrato
                . ' - Cuota ' . $cuota->numero_cuota,
            'subtotal' => $cuota->monto,
            'descuento' => $importeDescuento,
            'impuesto' => 0,
            'total' => $totalCuota,
            'estado' => 'PENDIENTE',
            'estado_id' => $estadoId,
            'fecha_venta' => now('America/Guayaquil'),
            'observaciones' => $anticipada ? 'Cobro anticipado de la renovación.' : 'Venta automática del calendario contractual.',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('ventas.venta_detalles')->insert([
            'venta_id' => $ventaId,
            'producto_id' => null,
            'tipo_item' => 'MEMBRESIA',
            'referencia_id' => $plan->id,
            'descripcion' => $plan->nombre . ' - Cuota ' . $cuota->numero_cuota,
            'cantidad' => 1,
            'precio_unitario' => $cuota->monto,
            'total_linea' => $cuota->monto,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('ventas.comprobantes')->insert([
            'venta_id' => $ventaId,
            'pago_id' => null,
            'tipo_comprobante' => 'RECIBO',
            'numero' => 'COMP-CUOTA-' . $cuota->id . $sufijo,
            'estado' => 'BORRADOR',
            'subtotal' => $cuota->monto,
            'impuesto' => 0,
            'total' => $totalCuota,
            'emitido_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('membresias.membresia_cuotas')->where('id', $cuota->id)->update([
            'venta_id' => $ventaId,
            'estado' => 'EMITIDA',
            'emitida_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('membresias.membresia_periodos')->where('id', $periodo->id)->update([
            'descuento_id' => $beneficio['descuento_id'],
            'descuento_importe' => $importeDescuento,
            'venta_id' => $ventaId,
            // Por adelantado, el período no empezó: sigue PROGRAMADO.
            'estado' => $anticipada ? $periodo->estado : 'PENDIENTE_PAGO',
            'updated_at' => now(),
        ]);

        // Un período R-E-N-O-V-A-D-O exige su propio pago. La
        // extensión contractual no concede acceso gratuito cuando
        // comienza el nuevo período.
        if (($periodo->renovacion_manual ?? false)
            && substr((string) $periodo->fecha_inicio, 0, 10) <= $hoy
            && $membresia->estado === 'ACTIVA') {
            $estadoPendiente = DB::table('configuracion.estados_catalogo')
                ->where('entidad', 'MEMBRESIA')
                ->where('valor_interno', 'PENDIENTE_PAGO')
                ->where('activo', true)->value('id');
            if (! $estadoPendiente) {
                throw new \RuntimeException('Falta el estado PENDIENTE_PAGO para membresías.');
            }
            DB::table('membresias.membresias')->where('id', $membresia->id)->update([
                'estado' => 'PENDIENTE_PAGO',
                'estado_id' => $estadoPendiente,
                'updated_at' => now(),
            ]);
        }

        // Sincronizar Cartera después de enlazar la cuota a la venta:
        // así el vencimiento proviene de la cuota, no de dias_gracia.
        $this->cartera->sincronizarVenta((int) $ventaId);
        DB::table('cuentas_cobrar.cuentas')->where('venta_id', $ventaId)
            ->update(['fecha_vencimiento' => $cuota->fecha_vencimiento, 'updated_at' => now()]);

        return (int) $ventaId;
    }
}
