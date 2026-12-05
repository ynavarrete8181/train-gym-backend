<?php

use App\Services\Membresias\ContratoMembresiaServicio;
use App\Services\Membresias\DescuentoDeportistaServicio;
use App\Services\Membresias\EmisionCuotasServicio;
use App\Services\Membresias\HistorialComercialMembresiaServicio;
use App\Services\Membresias\RenovacionContratoProgramadoServicio;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * MEMB-000045 (Geovanny Cevallos), decisión final de la administración: los $50 del
 * 01/12/2026 (VENTA-20261201093911-819, transferencia 11767409) pagan el período del
 * 01/11 al 30/11. El período vigente, del 01/12 al 31/12/2026, es una renovación que
 * queda pendiente de pago.
 *
 * 1. Revierte la migración 2026_12_04_120000: período 1 vuelve al 01/11–30/11, pagado.
 * 2. Renueva del 01/12 al 31/12 con las reglas del sistema calculadas al 29/11 (cuando
 *    debió renovarse) y emite la venta pendiente como el proceso diario.
 *
 * Solo actúa si el contrato tiene un único período 01/12–31/12 con la venta pagada.
 */
return new class extends Migration
{
    private const CONTRATO = 'MEMB-000045';

    public function up(): void
    {
        $m = DB::table('membresias.membresias')->where('codigo_contrato', self::CONTRATO)->first();
        if (! $m) {
            return;
        }
        $periodos = DB::table('membresias.membresia_periodos')->where('membresia_id', $m->id)->get();
        $periodo = $periodos->first();
        if ($periodos->count() !== 1 || substr((string) $periodo->fecha_inicio, 0, 10) !== '2026-12-01'
            || substr((string) $periodo->fecha_fin, 0, 10) !== '2026-12-31' || ! $periodo->venta_id) {
            return;
        }
        $venta = DB::table('ventas.ventas')->where('id', $periodo->venta_id)->first();
        if (! $venta || $venta->estado !== 'PAGADA') {
            return;
        }

        $usuarioId = DB::table('seguridad.users')->where('email', 'root@revive.local')->value('id');

        DB::transaction(function () use ($m, $periodo, $venta, $usuarioId): void {
            $ahora = now();
            $condiciones = json_decode((string) $m->condiciones_contratadas, true) ?: [];
            $condiciones['fecha_inicio'] = '2026-11-01';
            $condiciones['fecha_primer_pago'] = '2026-11-01';

            // 1. El pago corresponde a noviembre.
            DB::table('membresias.membresia_periodos')->where('id', $periodo->id)->update([
                'fecha_inicio' => '2026-11-01', 'fecha_fin' => '2026-11-30', 'estado' => 'VENCIDA', 'updated_at' => $ahora,
            ]);
            DB::table('membresias.membresia_cuotas')->where('periodo_id', $periodo->id)->update([
                'fecha_programada_emision' => '2026-11-01', 'fecha_vencimiento' => '2026-11-01', 'updated_at' => $ahora,
            ]);
            DB::table('cuentas_cobrar.cuentas')->where('venta_id', $venta->id)
                ->update(['fecha_vencimiento' => '2026-11-01', 'updated_at' => $ahora]);
            if ($periodo->descuento_id) {
                DB::table('membresias.descuentos_deportistas')->where('id', $periodo->descuento_id)
                    ->update(['fecha_inicio' => '2026-11-01', 'updated_at' => $ahora]);
            }
            // Activa solo para renovar con el proceso normal (exige contrato activo).
            DB::table('membresias.membresias')->where('id', $m->id)->update([
                'fecha_inicio' => '2026-11-01',
                'fecha_fin' => '2026-11-30',
                'estado' => 'ACTIVA',
                'estado_id' => DB::table('configuracion.estados_catalogo')->where('entidad', 'MEMBRESIA')
                    ->where('valor_interno', 'ACTIVA')->value('id'),
                'condiciones_contratadas' => json_encode($condiciones, JSON_UNESCAPED_UNICODE),
                'updated_at' => $ahora,
            ]);

            $motivo = 'Decisión de la administración: los $'.number_format((float) $venta->total, 2).' ('.$venta->numero
                .', transferencia 11767409) pagan el período del 01/11 al 30/11/2026. El período vigente, del 01/12 al 31/12, queda pendiente de pago.';
            DB::table('membresias.membresia_movimientos')->insert([
                'membresia_id' => $m->id, 'tipo' => 'CORRECCION_DATOS', 'estado' => 'CONFIRMADO',
                'fecha_efectiva' => '2026-11-01', 'motivo' => $motivo,
                'usuario_id' => $usuarioId, 'autorizado_por' => $usuarioId,
                'detalle' => json_encode(['venta' => $venta->numero, 'periodo_pagado' => '2026-11-01 a 2026-11-30',
                    'reemplaza' => '2026_12_04_120000'], JSON_UNESCAPED_UNICODE),
                'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
            DB::table('auditoria.eventos')->insert([
                'usuario_nombre' => 'Sistema (migración)', 'modulo' => 'membresias', 'tabla' => 'membresias.membresias',
                'registro_id' => (string) $m->id, 'accion' => 'ACTUALIZAR', 'descripcion' => self::CONTRATO.': '.$motivo,
                'datos_antes' => json_encode(['membresia' => $m, 'periodo' => $periodo], JSON_UNESCAPED_UNICODE),
                'created_at' => $ahora,
            ]);

            // 2. Renovación del 01/12 al 31/12, calculada al 29/11 y guardada igual que
            // RenovacionContratoProgramadoServicio::registrar.
            $dia = Carbon::parse('2026-11-29 12:00:00', 'America/Guayaquil');
            Carbon::setTestNow($dia);
            CarbonImmutable::setTestNow($dia->toImmutable());
            try {
                $p = app(RenovacionContratoProgramadoServicio::class)->previsualizar((int) $m->id, true);
            } finally {
                Carbon::setTestNow();
                CarbonImmutable::setTestNow();
            }
            if ($p['fecha_inicio'] !== '2026-12-01' || $p['fecha_fin'] !== '2026-12-31') {
                throw new RuntimeException('La renovación de '.self::CONTRATO.' no dio el período esperado: '
                    .$p['fecha_inicio'].' al '.$p['fecha_fin']);
            }

            $ahora = now();
            $periodoId = DB::table('membresias.membresia_periodos')->insertGetId([
                'membresia_id' => $m->id, 'numero_periodo' => $p['numero_periodo_nuevo'],
                'fecha_inicio' => $p['fecha_inicio'], 'fecha_fin' => $p['fecha_fin'], 'precio' => $p['precio'],
                'estado' => 'PROGRAMADO', 'renovacion_manual' => true, 'venta_id' => null,
                'generado_at' => $ahora, 'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
            $cuotaId = DB::table('membresias.membresia_cuotas')->insertGetId([
                'membresia_id' => $m->id, 'periodo_id' => $periodoId, 'numero_cuota' => $p['numero_periodo_nuevo'],
                'monto' => $p['precio'], 'fecha_programada_emision' => $p['fecha_emision'],
                'fecha_vencimiento' => $p['fecha_vencimiento'], 'estado' => 'PROGRAMADA',
                'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
            DB::table('membresias.membresias')->where('id', $m->id)->update([
                'cantidad_periodos_contratados' => $p['numero_periodo_nuevo'],
                'fecha_fin' => $p['fecha_fin'],
                'updated_at' => $ahora,
            ]);
            app(DescuentoDeportistaServicio::class)->continuarEnPeriodo($periodoId, $usuarioId);
            app(ContratoMembresiaServicio::class)->registrarPrecioRenovado((int) $m->id, (int) $p['numero_periodo_nuevo'],
                (float) $p['precio_anterior'], (float) $p['precio'], (string) $p['origen_precio']);
            app(HistorialComercialMembresiaServicio::class)->registrarContrato((int) $m->id, 'RENOVACION_MANUAL', $p + [
                'periodo_id' => $periodoId, 'cuota_id' => $cuotaId, 'usuario_id' => $usuarioId,
                'fecha_fin_anterior' => $p['vigencia_actual'], 'fecha_fin_nueva' => $p['fecha_fin'],
            ], 'Renovación del 01/12/2026 al 31/12/2026, pendiente de pago (corrección administrativa).');
        });

        // Igual que el proceso diario: emite la venta pendiente de diciembre.
        app(EmisionCuotasServicio::class)->procesar();
    }

    public function down(): void
    {
        // Corrección de datos reales: la copia previa queda en auditoria.eventos.
    }
};
