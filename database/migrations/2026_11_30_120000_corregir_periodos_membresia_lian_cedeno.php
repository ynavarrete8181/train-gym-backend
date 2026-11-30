<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Corrección de MEMB-000013 (Lian Cedeño).
 *
 * El 04/11/2026 se registró la membresía con un único período del 23/09 al
 * 22/10 y se le asignó el cobro de $80 (transferencia 2680). El recibo del
 * sistema anterior confirma que ese pago correspondía al mes del 23/10 al
 * 22/11; el mes del 23/09 al 22/10 se pagó antes, cuando Revive aún no se usaba.
 *
 * Queda:
 * - Período 1: 23/09 al 22/10, pagado fuera del sistema (sin venta ni cuota).
 * - Período 2: 23/10 al 22/11, con la venta y la cuota del cobro del 04/11.
 * - El contrato termina el 22/11.
 *
 * Solo actúa si los datos siguen exactamente como se registraron; si ya se
 * corrigieron (o el contrato no existe), no hace nada.
 */
return new class extends Migration
{
    private const CONTRATO = 'MEMB-000013';
    private const VENTA = 'VENTA-20261104131329-306';

    public function up(): void
    {
        $m = DB::table('membresias.membresias')->where('codigo_contrato', self::CONTRATO)->first();
        $venta = DB::table('ventas.ventas')->where('numero', self::VENTA)->first();
        if (! $m || ! $venta || (int) $venta->membresia_id !== (int) $m->id) {
            return;
        }

        $periodos = DB::table('membresias.membresia_periodos')->where('membresia_id', $m->id)->orderBy('numero_periodo')->get();
        $p1 = $periodos->first();
        if ($periodos->count() !== 1
            || substr((string) $p1->fecha_inicio, 0, 10) !== '2026-09-23'
            || substr((string) $p1->fecha_fin, 0, 10) !== '2026-10-22'
            || (int) $p1->venta_id !== (int) $venta->id) {
            return;
        }

        DB::transaction(function () use ($m, $venta, $p1): void {
            $ahora = now();
            $usuarioId = DB::table('seguridad.users')->where('email', 'root@revive.local')->value('id');

            $p2 = DB::table('membresias.membresia_periodos')->insertGetId([
                'membresia_id' => $m->id,
                'numero_periodo' => 2,
                'fecha_inicio' => '2026-10-23',
                'fecha_fin' => '2026-11-22',
                'precio' => $p1->precio,
                'estado' => '2026-11-22' < now('America/Guayaquil')->toDateString() ? 'VENCIDA' : 'ACTIVA',
                'venta_id' => $venta->id,
                'renovacion_manual' => true,
                'descuento_importe' => 0,
                'generado_at' => $ahora,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);

            // El mes anterior se pagó fuera del sistema: sin venta ni cuota.
            DB::table('membresias.membresia_periodos')->where('id', $p1->id)->update(['venta_id' => null, 'updated_at' => $ahora]);

            // La cuota cobrada el 04/11 pasa a ser la del período 2.
            DB::table('membresias.membresia_cuotas')->where('periodo_id', $p1->id)->where('venta_id', $venta->id)->update([
                'periodo_id' => $p2,
                'numero_cuota' => 2,
                'fecha_programada_emision' => '2026-10-23',
                'fecha_vencimiento' => '2026-10-23',
                'updated_at' => $ahora,
            ]);

            DB::table('membresias.membresias')->where('id', $m->id)->update([
                'fecha_fin' => '2026-11-22',
                'cantidad_periodos_contratados' => 2,
                'updated_at' => $ahora,
            ]);

            DB::table('cuentas_cobrar.cuentas')->where('venta_id', $venta->id)->update(['fecha_vencimiento' => '2026-10-23', 'updated_at' => $ahora]);
            DB::table('ventas.pagos')->where('venta_id', $venta->id)->whereNull('referencia')->update(['referencia' => '2680', 'updated_at' => $ahora]);

            DB::table('membresias.membresia_movimientos')->insert([
                'membresia_id' => $m->id,
                'tipo' => 'CORRECCION_DATOS',
                'estado' => 'CONFIRMADO',
                'fecha_efectiva' => '2026-10-23',
                'motivo' => 'El cobro de $80 del 04/11/2026 (transferencia 2680) corresponde al mes del 23/10 al 22/11, según el recibo del sistema anterior. El mes del 23/09 al 22/10 se pagó antes de usar Revive.',
                'usuario_id' => $usuarioId,
                'autorizado_por' => $usuarioId,
                'detalle' => json_encode([
                    'venta' => self::VENTA,
                    'periodo_1' => ['desde' => '2026-09-23', 'hasta' => '2026-10-22', 'cobro' => 'Sistema anterior'],
                    'periodo_2' => ['desde' => '2026-10-23', 'hasta' => '2026-11-22', 'cobro' => self::VENTA],
                    'fecha_fin_anterior' => '2026-10-22',
                    'fecha_fin_nueva' => '2026-11-22',
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
        });
    }

    public function down(): void
    {
        // Corrección de datos reales: no se revierte automáticamente.
    }
};
