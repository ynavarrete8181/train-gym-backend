<?php

namespace App\Services\Membresias;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Política C (según tipo de contrato).
 *
 * Fase 1: valida y calcula propuestas; NO cambia membresías, pagos,
 * cartera, cuotas, agendas ni estados. Ejecutar operaciones requiere
 * servicios transaccionales de las fases 2 a 4.
 */
final class PoliticaCicloVidaMembresia
{
    public const CONGELAR = 'CONGELAR';
    public const CANCELAR_PROGRAMACION = 'CANCELAR_PROGRAMACION';
    public const PRORROGAR_CONGELACION = 'PRORROGAR_CONGELACION';
    public const REACTIVAR = 'REACTIVAR';
    public const ANULAR_CONGELACION = 'ANULAR_CONGELACION';
    public const CERRAR = 'CERRAR';
    public const REAPERTURA_EXCEPCIONAL = 'REAPERTURA_EXCEPCIONAL';
    public const RECONTRATAR = 'RECONTRATAR';
    public const EDITAR_VIGENCIA = 'EDITAR_VIGENCIA';

    public const TIEMPO = 'TIEMPO';
    public const FACTURACION = 'FACTURACION';

    /**
     * Un intervalo cerrado [inicio, fin] incluye ambos extremos.
     * No se permiten solicitudes retroactivas salvo flujo excepcional.
     *
     * @return array{fecha_inicio:string, fecha_fin:string, dias:int}
     */
    public function validarIntervalo(string $inicio, string $fin, ?string $hoy = null, int $diasRetroactivos = 0): array
    {
        try {
            $desde = CarbonImmutable::createFromFormat('!Y-m-d', $inicio);
            $hasta = CarbonImmutable::createFromFormat('!Y-m-d', $fin);
            $fechaHoy = CarbonImmutable::createFromFormat('!Y-m-d', $hoy ?? now('America/Guayaquil')->toDateString());
        } catch (\Throwable) {
            throw ValidationException::withMessages(['fecha_inicio' => 'Las fechas deben tener formato AAAA-MM-DD.']);
        }

        if (! $desde || ! $hasta || ! $fechaHoy
            || $desde->format('Y-m-d') !== $inicio || $hasta->format('Y-m-d') !== $fin) {
            throw ValidationException::withMessages(['fecha_inicio' => 'Las fechas indicadas no son válidas.']);
        }
        if ($hasta->lessThan($desde)) {
            throw ValidationException::withMessages(['fecha_fin' => 'La fecha final no puede ser anterior al inicio.']);
        }
        if ($desde->lessThan($fechaHoy) && $diasRetroactivos <= 0) {
            throw ValidationException::withMessages(['fecha_inicio' => 'La congelación retroactiva requiere autorización excepcional.']);
        }
        // Excepción de administración: el cliente avisó tarde (p. ej. estuvo enfermo).
        if ($desde->lessThan($fechaHoy->subDays($diasRetroactivos))) {
            throw ValidationException::withMessages([
                'fecha_inicio' => "La congelación solo puede empezar hasta {$diasRetroactivos} días antes de hoy.",
            ]);
        }

        return [
            'fecha_inicio' => $desde->toDateString(),
            'fecha_fin' => $hasta->toDateString(),
            'dias' => (int) $desde->diffInDays($hasta) + 1,
        ];
    }

    public function validarCongelacion(
        string $estado,
        string $tipo,
        bool $existeSuspensionNoTerminada,
        bool $hayCuotasProgramadas,
        bool $excepcional = false
    ): void {
        // Administración puede congelar por tiempo un contrato con la cuota del mes por cobrar.
        $pendienteAutorizado = $excepcional && strtoupper($estado) === 'PENDIENTE_PAGO' && strtoupper($tipo) === self::TIEMPO;
        if (strtoupper($estado) !== 'ACTIVA' && ! $pendienteAutorizado) {
            throw ValidationException::withMessages([
                'estado' => 'Solo se puede congelar una membresía activa. Otros casos requieren revisión administrativa.',
            ]);
        }
        if ($existeSuspensionNoTerminada) {
            throw ValidationException::withMessages([
                'membresia_id' => 'Ya existe una congelación pendiente o vigente. No se permiten períodos solapados.',
            ]);
        }
        if (! in_array(strtoupper($tipo), [self::TIEMPO, self::FACTURACION], true)) {
            throw ValidationException::withMessages(['tipo' => 'Selecciona congelación de tiempo o de facturación.']);
        }
        if (strtoupper($tipo) === self::FACTURACION && ! $hayCuotasProgramadas) {
            throw ValidationException::withMessages([
                'tipo' => 'La congelación de facturación requiere obligaciones programadas y una revisión financiera.',
            ]);
        }
    }

    public function validarReactivacion(string $estado, bool $haySuspensionVigente): void
    {
        if (strtoupper($estado) !== 'CONGELADA' || ! $haySuspensionVigente) {
            throw ValidationException::withMessages([
                'estado' => 'La reactivación solo procede con una congelación vigente.',
            ]);
        }
    }

    public function validarCierre(string $estado, string $motivo, bool $esPase = false): void
    {
        // El pase sigue disponible aunque termine su fecha de uso: se puede cerrar.
        if (in_array(strtoupper($estado), $esPase ? ['CANCELADA'] : ['CANCELADA', 'VENCIDA'], true)) {
            throw ValidationException::withMessages([
                'estado' => 'El contrato ya finalizó. Requiere recontratación o reapertura excepcional.',
            ]);
        }
        if (trim($motivo) === '') {
            throw ValidationException::withMessages([
                'motivo' => 'El cierre anticipado requiere un motivo.',
            ]);
        }
    }

    public function tipoSugerido(bool $contratoConCuotas, bool $pagadoCompletamente): string
    {
        return $contratoConCuotas && ! $pagadoCompletamente ? self::FACTURACION : self::TIEMPO;
    }

    /**
     * Calcula los días completos de una congelación al regresar antes o
     * en la fecha autorizada. El día del regreso vuelve a ser deportivo.
     *
     * @return array{fecha_regreso:string, fecha_fin_real:string, dias_reconocidos:int}
     */
    public function calcularRegreso(
        string $fechaInicio, string $fechaFinAutorizada, string $fechaRegreso
    ): array {
        $inicio = CarbonImmutable::createFromFormat('!Y-m-d', substr($fechaInicio, 0, 10));
        $finAutorizado = CarbonImmutable::createFromFormat('!Y-m-d', substr($fechaFinAutorizada, 0, 10));
        $regreso = CarbonImmutable::createFromFormat('!Y-m-d', substr($fechaRegreso, 0, 10));
        if (! $inicio || ! $finAutorizado || ! $regreso) {
            throw ValidationException::withMessages(['fecha' => 'El período de reactivación tiene fechas inválidas.']);
        }
        if ($regreso->lessThanOrEqualTo($inicio)) {
            throw ValidationException::withMessages([
                'fecha' => 'La reactivación exige al menos un día completo de suspensión.',
            ]);
        }
        $finReal = $regreso->subDay();
        if ($finReal->greaterThan($finAutorizado)) {
            throw ValidationException::withMessages([
                'fecha' => 'El regreso excede la fecha autorizada; requiere revisión administrativa.',
            ]);
        }
        return [
            'fecha_regreso' => $regreso->toDateString(),
            'fecha_fin_real' => $finReal->toDateString(),
            'dias_reconocidos' => (int) $inicio->diffInDays($finReal) + 1,
        ];
    }

    public function calcularFinAjustado(string $finOriginal, int $diasReconocidos): string
    {
        if ($diasReconocidos < 0) {
            throw ValidationException::withMessages(['dias' => 'Los días reconocidos no pueden ser negativos.']);
        }
        return CarbonImmutable::parse($finOriginal)->addDays($diasReconocidos)->toDateString();
    }

    /**
     * Cómo queda el calendario al congelar por TIEMPO. Es la misma regla que aplica la
     * reactivación: cada tramo que empieza o termina desde el inicio de la congelación se corre.
     *
     * @param  list<array{numero:int, inicio:string, fin:string}>  $periodos  Vigentes, en orden.
     * @param  array{numero_periodo:int, vencimiento:string, saldo:float}|null  $porCobrar  Cuota emitida sin pagar.
     * @param  string|null  $cobroProgramado  Fecha de la próxima cuota aún no emitida: conserva su calendario.
     */
    public function proyectarCalendario(array $periodos, string $inicio, string $fin, string $finContrato,
        ?int $diaPago, ?array $porCobrar = null, ?string $cobroProgramado = null): ?array
    {
        $dias = (int) CarbonImmutable::parse($inicio)->diffInDays(CarbonImmutable::parse($fin)) + 1;
        $mover = fn (string $fecha): string => $fecha >= $inicio
            ? CarbonImmutable::parse($fecha)->addDays($dias)->toDateString() : $fecha;
        $nuevos = array_map(fn (array $p): array => $p + [
            'inicio_nuevo' => $mover($p['inicio']), 'fin_nuevo' => $mover($p['fin']),
        ], $periodos);

        // El mes que interesa: el que está por cobrar y se corre completo; si no, el del regreso.
        $regreso = CarbonImmutable::parse($fin)->addDay()->toDateString();
        $elegido = null;
        foreach ($nuevos as $p) {
            if ($porCobrar && $p['numero'] === $porCobrar['numero_periodo'] && $p['inicio_nuevo'] !== $p['inicio']) {
                $elegido = $p;
                break;
            }
            if ($elegido === null && $p['fin'] >= $inicio && $p['fin_nuevo'] >= $regreso) {
                $elegido = $p;
            }
        }
        if ($elegido === null) {
            return null;
        }
        $seCorre = $elegido['inicio_nuevo'] !== $elegido['inicio'];
        $deEseMes = $porCobrar && $porCobrar['numero_periodo'] === $elegido['numero'];

        return [
            'periodo' => $elegido,
            'mes_completo' => $seCorre,
            'siguiente_mes' => CarbonImmutable::parse($elegido['fin_nuevo'])->addDay()->toDateString(),
            'dia_pago_anterior' => $diaPago,
            // Con cuotas ya programadas el calendario de cobros no cambia.
            'dia_pago_nuevo' => $diaPago && $cobroProgramado === null
                ? (int) CarbonImmutable::parse($finContrato)->addDays($dias + 1)->day : $diaPago,
            'cobro_programado' => $cobroProgramado,
            'cuota_por_cobrar' => $deEseMes ? [
                'saldo' => $porCobrar['saldo'],
                'vencimiento_anterior' => $porCobrar['vencimiento'],
                'vencimiento_nuevo' => $seCorre
                    ? CarbonImmutable::parse($porCobrar['vencimiento'])->addDays($dias)->toDateString()
                    : $porCobrar['vencimiento'],
            ] : null,
        ];
    }
}
