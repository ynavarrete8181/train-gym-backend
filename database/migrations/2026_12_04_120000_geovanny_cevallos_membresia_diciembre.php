<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Database\Migrations\Migration;

/**
 * MEMB-000045 (Geovanny Cevallos, cédula 1312893066) se asignó el 01/12/2026 con el
 * período del 01/11 al 30/11, por lo que nació vencida. La administración confirmó que
 * los $50 (transferencia 11767409, COBRO-20261201-0001) pagaban diciembre; el período
 * de noviembre se registró solo como prueba.
 *
 * Se trasladan al 01/12–31/12/2026 el contrato, su período, la cuota, la cuenta por
 * cobrar y el inicio del descuento acordado. La venta pagada no cambia. El contrato y
 * el período quedan activos y la renovación automática seguirá desde el 01/01/2027.
 *
 * Solo actúa si el contrato tiene un único período 01/11–30/11 con su venta pagada.
 */
return new class extends Migration
{
    private const CONTRATO = 'MEMB-000045';
    private const INICIO = '2026-12-01';
    private const FIN = '2026-12-31';

    public function up(): void
    {
        $m = DB::table('membresias.membresias')->where('codigo_contrato', self::CONTRATO)->first();
        if (! $m) {
            return;
        }
        $periodos = DB::table('membresias.membresia_periodos')->where('membresia_id', $m->id)->get();
        $periodo = $periodos->first();
        if ($periodos->count() !== 1 || substr((string) $periodo->fecha_inicio, 0, 10) !== '2026-11-01'
            || substr((string) $periodo->fecha_fin, 0, 10) !== '2026-11-30' || ! $periodo->venta_id) {
            return;
        }
        $venta = DB::table('ventas.ventas')->where('id', $periodo->venta_id)->first();
        if (! $venta || $venta->estado !== 'PAGADA') {
            return;
        }

        DB::transaction(function () use ($m, $periodo, $venta): void {
            $ahora = now();
            $usuarioId = DB::table('seguridad.users')->where('email', 'root@revive.local')->value('id');
            $antes = [
                'membresia' => (array) $m,
                'periodo' => (array) $periodo,
                'cuotas' => DB::table('membresias.membresia_cuotas')->where('periodo_id', $periodo->id)->get()->all(),
                'cuenta' => DB::table('cuentas_cobrar.cuentas')->where('venta_id', $venta->id)->get()->all(),
                'descuento' => $periodo->descuento_id
                    ? DB::table('membresias.descuentos_deportistas')->where('id', $periodo->descuento_id)->first() : null,
            ];

            $condiciones = json_decode((string) $m->condiciones_contratadas, true) ?: [];
            $condiciones['fecha_inicio'] = self::INICIO;
            $condiciones['fecha_primer_pago'] = self::INICIO;

            DB::table('membresias.membresias')->where('id', $m->id)->update([
                'fecha_inicio' => self::INICIO,
                'fecha_fin' => self::FIN,
                'estado' => 'ACTIVA',
                'estado_id' => DB::table('configuracion.estados_catalogo')->where('entidad', 'MEMBRESIA')
                    ->where('valor_interno', 'ACTIVA')->value('id'),
                'condiciones_contratadas' => json_encode($condiciones, JSON_UNESCAPED_UNICODE),
                'updated_at' => $ahora,
            ]);
            DB::table('membresias.membresia_periodos')->where('id', $periodo->id)->update([
                'fecha_inicio' => self::INICIO,
                'fecha_fin' => self::FIN,
                'estado' => 'ACTIVA',
                'updated_at' => $ahora,
            ]);
            DB::table('membresias.membresia_cuotas')->where('periodo_id', $periodo->id)->update([
                'fecha_programada_emision' => self::INICIO,
                'fecha_vencimiento' => self::INICIO,
                'updated_at' => $ahora,
            ]);
            DB::table('cuentas_cobrar.cuentas')->where('venta_id', $venta->id)
                ->update(['fecha_vencimiento' => self::INICIO, 'updated_at' => $ahora]);
            if ($periodo->descuento_id) {
                DB::table('membresias.descuentos_deportistas')->where('id', $periodo->descuento_id)
                    ->where('fecha_inicio', '2026-11-01')
                    ->update(['fecha_inicio' => self::INICIO, 'updated_at' => $ahora]);
            }

            $motivo = 'El pago de $'.number_format((float) $venta->total, 2).' ('.$venta->numero
                .', transferencia 11767409) corresponde a diciembre: el período pasa del 01/11–30/11 al 01/12–31/12/2026. '
                .'El período de noviembre fue un registro de prueba.';

            DB::table('membresias.membresia_movimientos')->insert([
                'membresia_id' => $m->id,
                'tipo' => 'CORRECCION_DATOS',
                'estado' => 'CONFIRMADO',
                'fecha_efectiva' => self::INICIO,
                'motivo' => $motivo,
                'usuario_id' => $usuarioId,
                'autorizado_por' => $usuarioId,
                'detalle' => json_encode([
                    'venta' => $venta->numero,
                    'periodo_anterior' => '2026-11-01 a 2026-11-30',
                    'periodo_nuevo' => self::INICIO.' a '.self::FIN,
                    'estado_anterior' => $m->estado,
                    'estado_nuevo' => 'ACTIVA',
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);

            DB::table('auditoria.eventos')->insert([
                'usuario_nombre' => 'Sistema (migración)',
                'modulo' => 'membresias',
                'tabla' => 'membresias.membresias',
                'registro_id' => (string) $m->id,
                'accion' => 'ACTUALIZAR',
                'descripcion' => self::CONTRATO.': '.$motivo,
                'datos_antes' => json_encode($antes, JSON_UNESCAPED_UNICODE),
                'created_at' => $ahora,
            ]);
        });
    }

    public function down(): void
    {
        // Corrección de datos reales: la copia previa queda en auditoria.eventos.
    }
};
