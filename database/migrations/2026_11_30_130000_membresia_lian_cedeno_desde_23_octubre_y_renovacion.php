<?php

use App\Services\Membresias\ContratoMembresiaServicio;
use App\Services\Membresias\DescuentoDeportistaServicio;
use App\Services\Membresias\EmisionCuotasServicio;
use App\Services\Membresias\HistorialComercialMembresiaServicio;
use App\Services\Membresias\RenovacionContratoProgramadoServicio;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * MEMB-000013 (Lian Cedeño), segundo paso de la corrección.
 *
 * Lo pedido por la administración:
 * 1. En Revive, la membresía se asigna desde el 23/10/2026 hasta el 22/11/2026
 *    (período 1), pagada con el cobro del 04/11 por transferencia N.º 2680.
 *    El mes del 23/09 al 22/10 pertenece al sistema anterior y no se registra.
 * 2. Se renueva del 23/11/2026 al 22/12/2026 con el proceso normal de Revive:
 *    renovación manual y emisión de la cuota, que deja la venta PENDIENTE en
 *    cuentas por cobrar del cliente y el contrato en Pendiente de pago.
 *
 * Solo actúa si el contrato está como lo dejó la migración 2026_11_30_120000
 * (período 1 sin venta del 23/09 y período 2 del 23/10 con la venta del cobro).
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
        if ($periodos->count() !== 2) {
            return;
        }
        [$viejo, $pagado] = [$periodos[0], $periodos[1]];
        if (substr((string) $viejo->fecha_inicio, 0, 10) !== '2026-09-23' || $viejo->venta_id !== null
            || substr((string) $pagado->fecha_inicio, 0, 10) !== '2026-10-23' || (int) $pagado->venta_id !== (int) $venta->id
            || DB::table('membresias.membresia_cuotas')->where('periodo_id', $viejo->id)->exists()
            || DB::table('membresias.descuentos_deportistas')->where('membresia_periodo_id', $viejo->id)->exists()) {
            return;
        }

        $usuarioId = DB::table('seguridad.users')->where('email', 'root@revive.local')->value('id');
        $ahora = now();

        DB::transaction(function () use ($m, $venta, $viejo, $pagado, $usuarioId, $ahora): void {
            // El período del 23/09 no tiene venta, cuota ni descuentos: se retira.
            DB::table('membresias.membresia_periodos')->where('id', $viejo->id)->delete();
            DB::table('membresias.membresia_periodos')->where('id', $pagado->id)->update([
                'numero_periodo' => 1, 'renovacion_manual' => false, 'updated_at' => $ahora,
            ]);
            DB::table('membresias.membresia_cuotas')->where('periodo_id', $pagado->id)->update([
                'numero_cuota' => 1, 'updated_at' => $ahora,
            ]);

            $condiciones = json_decode((string) $m->condiciones_contratadas, true) ?: [];
            $condiciones['fecha_inicio'] = '2026-10-23';
            $condiciones['fecha_primer_pago'] = '2026-10-23';

            // Activa solo para renovar con el proceso normal (exige contrato activo).
            DB::table('membresias.membresias')->where('id', $m->id)->update([
                'fecha_inicio' => '2026-10-23',
                'fecha_fin' => '2026-11-22',
                'cantidad_periodos_contratados' => 1,
                'condiciones_contratadas' => json_encode($condiciones, JSON_UNESCAPED_UNICODE),
                'estado' => 'ACTIVA',
                'estado_id' => DB::table('configuracion.estados_catalogo')->where('entidad', 'MEMBRESIA')
                    ->where('valor_interno', 'ACTIVA')->value('id'),
                'updated_at' => $ahora,
            ]);

            DB::table('membresias.membresia_movimientos')->insert([
                'membresia_id' => $m->id,
                'tipo' => 'CORRECCION_DATOS',
                'estado' => 'CONFIRMADO',
                'fecha_efectiva' => '2026-10-23',
                'motivo' => 'La membresía en Revive inicia el 23/10/2026: período 1 del 23/10 al 22/11, pagado el 04/11 por transferencia N.º 2680 (Andrea Amén). El mes del 23/09 al 22/10 pertenece al sistema anterior.',
                'usuario_id' => $usuarioId,
                'autorizado_por' => $usuarioId,
                'detalle' => json_encode([
                    'venta' => self::VENTA,
                    'periodo_retirado' => ['desde' => '2026-09-23', 'hasta' => '2026-10-22'],
                    'fecha_inicio_anterior' => '2026-09-23',
                    'fecha_inicio_nueva' => '2026-10-23',
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);

            // La renovación debió hacerse antes del 22/11, cuando terminaba el
            // contrato. Se calcula con las reglas del sistema a esa fecha y se
            // guarda igual que RenovacionContratoProgramadoServicio::registrar.
            $dia = Carbon::parse('2026-11-22 12:00:00', 'America/Guayaquil');
            Carbon::setTestNow($dia);
            CarbonImmutable::setTestNow($dia->toImmutable());
            try {
                $p = app(RenovacionContratoProgramadoServicio::class)->previsualizar((int) $m->id, true);
            } finally {
                Carbon::setTestNow();
                CarbonImmutable::setTestNow();
            }
            if ($p['fecha_inicio'] !== '2026-11-23' || $p['fecha_fin'] !== '2026-12-22') {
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
            ], 'Renovación del 23/11/2026 al 22/12/2026, pendiente de pago (corrección administrativa).');
        });

        // Igual que el proceso diario: emite la venta pendiente de la cuota y
        // pasa el contrato a Pendiente de pago.
        app(EmisionCuotasServicio::class)->procesar();
    }

    public function down(): void
    {
        // Corrección de datos reales: no se revierte automáticamente.
    }
};
