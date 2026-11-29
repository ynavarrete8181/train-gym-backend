<?php

namespace App\Services\Agenda;

use Carbon\CarbonImmutable;

/**
 * Reglas puras (sin base de datos) del cupo semanal de reservas.
 *
 * - La semana va de lunes a domingo.
 * - Un día cuenta como "usado" si tiene una reserva vigente, asistida, no
 *   asistida o cancelada tarde. Dos reservas el mismo día cuentan como un día.
 * - Cancelar con menos de HORAS_CANCELACION de anticipación cuenta como usado.
 * - Una reserva sin entrada pasa a NO_ASISTIO MINUTOS_NO_ASISTIO después de
 *   su hora de inicio.
 */
class PoliticaReservaSemanal
{
    public const HORAS_CANCELACION = 2;

    public const MINUTOS_NO_ASISTIO = 30;

    /** Estados que ocupan un día de la semana del cliente. */
    public const ESTADOS_QUE_CUENTAN = ['RESERVADA', 'CONFIRMADA', 'ASISTIO', 'NO_ASISTIO'];

    /** @return array{0: string, 1: string} [lunes, domingo] en Y-m-d */
    public static function semana(string $fecha): array
    {
        $dia = CarbonImmutable::parse($fecha)->startOfDay();
        $lunes = $dia->subDays($dia->dayOfWeekIso - 1);

        return [$lunes->toDateString(), $lunes->addDays(6)->toDateString()];
    }

    /**
     * @param  string[]  $fechasUsadas  días (Y-m-d) ya ocupados en la semana
     * @return bool true si reservar en $fecha superaría el límite
     */
    public static function excedeLimite(array $fechasUsadas, string $fecha, ?int $limite): bool
    {
        if ($limite === null) {
            return false;
        }
        $fechasUsadas = array_values(array_unique($fechasUsadas));
        if (in_array($fecha, $fechasUsadas, true)) {
            return false; // ese día ya está contado
        }

        return count($fechasUsadas) >= $limite;
    }

    public static function esCancelacionTardia(string $fecha, string $horaInicio, CarbonImmutable $ahora): bool
    {
        $inicio = CarbonImmutable::parse($fecha.' '.substr($horaInicio, 0, 8), $ahora->getTimezone());

        return $ahora->greaterThan($inicio->subHours(self::HORAS_CANCELACION));
    }

    public static function debeMarcarNoAsistio(string $fecha, string $horaInicio, CarbonImmutable $ahora): bool
    {
        $inicio = CarbonImmutable::parse($fecha.' '.substr($horaInicio, 0, 8), $ahora->getTimezone());

        return $ahora->greaterThanOrEqualTo($inicio->addMinutes(self::MINUTOS_NO_ASISTIO));
    }

    /**
     * Límite de días por semana según la membresía.
     * null = sin límite (uso ilimitado o modalidad sin días definidos).
     */
    public static function limiteDias(?string $tipoProducto, ?int $diasPorSemana, ?bool $usoIlimitado): ?int
    {
        if ($tipoProducto === 'PASE_DIARIO') {
            return 1;
        }
        if ($usoIlimitado || ! $diasPorSemana) {
            return null;
        }

        return max(1, min(7, $diasPorSemana));
    }
}
