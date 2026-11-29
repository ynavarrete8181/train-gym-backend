<?php

namespace App\Services\Membresias;

use App\Services\CuentasCobrar\CarteraServicio;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class CobroProgramadoMembresiaServicio
{
    public function __construct(
        private readonly MembresiaServicio $membresias,
        private readonly CarteraServicio $cartera,
        private readonly DescuentoDeportistaServicio $descuentos,
        private readonly EmisionCuotasServicio $emisionCuotas,
    ) {
    }

    public function procesar(?string $fecha = null): array
    {
        $hoy = Carbon::parse($fecha ?: now('America/Guayaquil')->toDateString())->startOfDay();
        $creadas = 0;
        $omitidas = 0;

        $ids = DB::table('membresias.membresias')
            ->whereNull('cantidad_periodos_contratados')
            ->where('generar_venta_automatica', true)
            ->whereNotNull('dia_pago')
            ->whereNotNull('proxima_fecha_cobro')
            ->whereDate('proxima_fecha_cobro', '<=', $hoy->toDateString())
            ->whereNotIn('estado', ['CANCELADA', 'VENCIDA', 'CONGELADA'])
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $id) {
            DB::transaction(function () use ($id, $hoy, &$creadas, &$omitidas): void {
                $membresia = DB::table('membresias.membresias')
                    ->where('id', $id)
                    ->lockForUpdate()
                    ->first();

                // La selección de IDs ocurre fuera de la transacción. Tras adquirir
                // el bloqueo, otra ejecución pudo cobrar y avanzar esta fecha.
                // Revalidar evita emitir una venta futura o duplicar obligaciones.
                if (! $membresia || $membresia->cantidad_periodos_contratados !== null
                    || ! $membresia->generar_venta_automatica || ! $membresia->dia_pago
                    || ! $membresia->proxima_fecha_cobro
                    || substr((string) $membresia->proxima_fecha_cobro, 0, 10) > $hoy->toDateString()
                    || in_array($membresia->estado, ['CANCELADA', 'VENCIDA', 'CONGELADA'], true)) {
                    $omitidas++;
                    return;
                }

                // Defensa adicional: una suspensión financiera vigente tiene
                // prioridad aunque un proceso externo haya desincronizado el estado.
                if (DB::table('membresias.membresia_suspensiones')
                    ->where('membresia_id', $id)
                    ->where('tipo', 'FACTURACION')
                    ->where('estado', 'VIGENTE')
                    ->exists()) {
                    $omitidas++;
                    return;
                }

                $plan = DB::table('membresias.planes')->where('id', $membresia->plan_id)->first();
                if (! $plan) {
                    $omitidas++;
                    return;
                }

                $fechaCobro = Carbon::parse($membresia->proxima_fecha_cobro)->startOfDay();

                $periodo = DB::table('membresias.membresia_periodos')
                    ->where('membresia_id', $id)
                    ->orderByDesc('numero_periodo')
                    ->lockForUpdate()
                    ->first();

                if ($periodo && $fechaCobro->gt(Carbon::parse($periodo->fecha_fin)) && ($plan->renovable ?? false)) {
                    $periodo = $this->membresias->crearSiguientePeriodo((int) $id);
                    $membresia = DB::table('membresias.membresias')->where('id', $id)->first();
                    // Sin este registro la pestaña Renovaciones del contrato queda vacía.
                    app(HistorialComercialMembresiaServicio::class)->registrarContrato((int) $id, 'RENOVACION_AUTOMATICA', [
                        'periodo_id' => (int) $periodo->id,
                        'numero_periodo_nuevo' => (int) $periodo->numero_periodo,
                        'fecha_inicio' => $periodo->fecha_inicio,
                        'fecha_fin' => $periodo->fecha_fin,
                        'precio' => $periodo->precio,
                        'origen' => 'COBRO_PROGRAMADO',
                    ]);
                }

                if (! $periodo) {
                    $omitidas++;
                    return;
                }

                if (! $periodo->venta_id) {
                    $ventaExistente = DB::table('ventas.ventas')
                        ->where('membresia_id', $id)
                        ->where('estado', '!=', 'ANULADA')
                        ->whereDate('fecha_venta', $fechaCobro->toDateString())
                        ->first();

                    if ($ventaExistente) {
                        $ventaId = (int) $ventaExistente->id;
                    } else {
                        $estadoId = DB::table('configuracion.estados_catalogo')
                            ->where('entidad', 'VENTA')
                            ->where('valor_interno', 'PENDIENTE')
                            ->where('activo', true)
                            ->value('id');

                        $numero = 'VENTA-' . now()->format('YmdHis') . '-' . random_int(100, 999);
                        $concepto = $plan->nombre
                            . ' - ' . $membresia->codigo_contrato
                            . ' - Cobro programado '
                            . $fechaCobro->format('Y-m-d');

                        $beneficio = $this->descuentos->resolver(
                            (int) $membresia->deportista_id,
                            (int) $membresia->plan_id,
                            $membresia->modalidad_id ? (int) $membresia->modalidad_id : null,
                            // Descuento vigente al inicio del período que se cobra.
                            substr((string) $periodo->fecha_inicio, 0, 10),
                            (float) $periodo->precio,
                            $membresia->sede_id ? (int) $membresia->sede_id : null
                        );
                        $ventaId = DB::table('ventas.ventas')->insertGetId([
                            'cliente_id' => $membresia->deportista_id,
                            'membresia_id' => $id,
                            'caja_id' => null,
                            'usuario_id' => null,
                            'responsable_comercial_id' => null,
                            'numero' => $numero,
                            'origen_tipo' => 'MEMBRESIA_RENOVACION_AUTOMATICA',
                            'origen_id' => $id,
                            'generado_por_tipo' => 'SISTEMA',
                            'tipo_venta' => ($plan->tipo_producto ?? 'MEMBRESIA') === 'PASE_DIARIO' ? 'SERVICIO' : 'MEMBRESIA',
                            'concepto' => $concepto,
                            'subtotal' => $periodo->precio,
                            'descuento' => $beneficio['importe_descuento'],
                            'impuesto' => 0,
                            'total' => $beneficio['total'],
                            'estado' => 'PENDIENTE',
                            'estado_id' => $estadoId,
                            'fecha_venta' => $fechaCobro->copy()->setTime(8, 0),
                            'observaciones' => 'Venta generada automáticamente según el día habitual de pago de la membresía.',
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);

                        DB::table('ventas.venta_detalles')->insert([
                            'venta_id' => $ventaId,
                            'producto_id' => null,
                            'tipo_item' => 'MEMBRESIA',
                            'referencia_id' => $plan->id,
                            'descripcion' => $plan->nombre,
                            'cantidad' => 1,
                            'precio_unitario' => $periodo->precio,
                            'total_linea' => $periodo->precio,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);

                        DB::table('ventas.comprobantes')->insert([
                            'venta_id' => $ventaId,
                            'pago_id' => null,
                            'tipo_comprobante' => 'RECIBO',
                            'numero' => 'COMP-' . now()->format('YmdHis') . '-' . random_int(100, 999),
                            'estado' => 'BORRADOR',
                            'subtotal' => $periodo->precio,
                            'impuesto' => 0,
                            'total' => $beneficio['total'],
                            'emitido_at' => null,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);

                        DB::table('membresias.membresia_periodos')->where('id', $periodo->id)->update([
                            'descuento_id' => $beneficio['descuento_id'],
                            'descuento_importe' => $beneficio['importe_descuento'],
                            'updated_at' => now(),
                        ]);
                        $creadas++;
                    }

                    DB::table('membresias.membresia_periodos')
                        ->where('id', $periodo->id)
                        ->update([
                            'venta_id' => $ventaId,
                            'updated_at' => now(),
                        ]);

                    $this->cartera->sincronizarVenta($ventaId);
                } else {
                    $omitidas++;
                }

                $siguiente = $this->siguienteFechaMensual($fechaCobro, (int) $membresia->dia_pago);
                DB::table('membresias.membresias')
                    ->where('id', $id)
                    ->update([
                        'proxima_fecha_cobro' => ($plan->renovable ?? false) ? $siguiente->toDateString() : null,
                        'updated_at' => now(),
                    ]);
            });
        }

        $cuotas = $this->emisionCuotas->procesar($hoy->toDateString());

        return [
            ...$cuotas,
            'procesadas' => $ids->count(),
            'ventas_creadas' => $creadas,
            'omitidas' => $omitidas,
            'fecha' => $hoy->toDateString(),
        ];
    }

    private function siguienteFechaMensual(Carbon $fechaActual, int $diaPago): Carbon
    {
        $base = $fechaActual->copy()->addMonthNoOverflow()->startOfMonth();
        $dia = min($diaPago, $base->daysInMonth);
        return $base->day($dia);
    }
}
