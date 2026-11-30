<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Acuerdo de pago para MEMB-000013 (Lian Cedeño), indicado por la administración:
 * el período del 23/11 al 22/12/2026 (VENTA-CUOTA-52, $80) se paga hasta el
 * 23/12/2026. Hasta esa fecha la cuenta figura como pendiente, no vencida, y el
 * cliente conserva el acceso: el período y el contrato quedan activos (el
 * proceso diario solo suspende renovaciones sin pago cuyo período no está activo).
 *
 * Solo actúa si la venta sigue pendiente con vencimiento 23/11/2026.
 */
return new class extends Migration
{
    private const CONTRATO = 'MEMB-000013';
    private const VENCE = '2026-12-23';

    public function up(): void
    {
        $m = DB::table('membresias.membresias')->where('codigo_contrato', self::CONTRATO)->first();
        if (! $m) {
            return;
        }
        $periodo = DB::table('membresias.membresia_periodos')->where('membresia_id', $m->id)
            ->where('fecha_inicio', '2026-11-23')->where('fecha_fin', '2026-12-22')->first();
        $cuota = $periodo ? DB::table('membresias.membresia_cuotas')->where('periodo_id', $periodo->id)->first() : null;
        $venta = $cuota?->venta_id ? DB::table('ventas.ventas')->where('id', $cuota->venta_id)->first() : null;
        if (! $venta || $venta->estado !== 'PENDIENTE' || substr((string) $cuota->fecha_vencimiento, 0, 10) !== '2026-11-23') {
            return;
        }

        DB::transaction(function () use ($m, $periodo, $cuota, $venta): void {
            $ahora = now();
            $usuarioId = DB::table('seguridad.users')->where('email', 'root@revive.local')->value('id');

            DB::table('membresias.membresia_cuotas')->where('id', $cuota->id)->update(['fecha_vencimiento' => self::VENCE, 'updated_at' => $ahora]);
            DB::table('cuentas_cobrar.cuentas')->where('venta_id', $venta->id)->update(['fecha_vencimiento' => self::VENCE, 'updated_at' => $ahora]);
            DB::table('membresias.membresia_periodos')->where('id', $periodo->id)->update(['estado' => 'ACTIVA', 'updated_at' => $ahora]);
            DB::table('membresias.membresias')->where('id', $m->id)->update([
                'estado' => 'ACTIVA',
                'estado_id' => DB::table('configuracion.estados_catalogo')->where('entidad', 'MEMBRESIA')
                    ->where('valor_interno', 'ACTIVA')->value('id'),
                'updated_at' => $ahora,
            ]);

            DB::table('membresias.membresia_movimientos')->insert([
                'membresia_id' => $m->id,
                'tipo' => 'CORRECCION_DATOS',
                'estado' => 'CONFIRMADO',
                'fecha_efectiva' => '2026-11-23',
                'motivo' => 'Acuerdo de pago: el período del 23/11 al 22/12/2026 ('.$venta->numero.', $'.number_format((float) $venta->total, 2).') se paga hasta el 23/12/2026. Mientras tanto conserva el acceso.',
                'usuario_id' => $usuarioId,
                'autorizado_por' => $usuarioId,
                'detalle' => json_encode([
                    'venta' => $venta->numero,
                    'vencimiento_anterior' => '2026-11-23',
                    'vencimiento_nuevo' => self::VENCE,
                    'estado_anterior' => $m->estado,
                    'estado_nuevo' => 'ACTIVA',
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
