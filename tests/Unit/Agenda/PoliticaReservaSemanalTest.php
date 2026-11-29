<?php

namespace Tests\Unit\Agenda;

use App\Services\Agenda\PoliticaReservaSemanal as P;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class PoliticaReservaSemanalTest extends TestCase
{
    private function ahora(string $fechaHora): CarbonImmutable
    {
        return CarbonImmutable::parse($fechaHora, 'America/Guayaquil');
    }

    public function test_la_semana_va_de_lunes_a_domingo(): void
    {
        // 2026-11-29 es domingo; 2026-11-30 es lunes.
        $this->assertSame(['2026-11-23', '2026-11-29'], P::semana('2026-11-29'));
        $this->assertSame(['2026-11-30', '2026-12-06'], P::semana('2026-11-30'));
        $this->assertSame(['2026-11-30', '2026-12-06'], P::semana('2026-12-03'));
    }

    public function test_tres_dias_no_permite_un_cuarto_dia(): void
    {
        $usados = ['2026-11-30', '2026-12-02', '2026-12-04'];
        $this->assertTrue(P::excedeLimite($usados, '2026-12-05', 3));
        $this->assertFalse(P::excedeLimite(['2026-11-30', '2026-12-02'], '2026-12-04', 3));
    }

    public function test_otra_reserva_el_mismo_dia_no_consume_otro_dia(): void
    {
        $usados = ['2026-11-30', '2026-12-02', '2026-12-04'];
        $this->assertFalse(P::excedeLimite($usados, '2026-12-02', 3));
    }

    public function test_sin_limite_nunca_excede(): void
    {
        $this->assertFalse(P::excedeLimite(['2026-11-30', '2026-12-01', '2026-12-02'], '2026-12-03', null));
    }

    public function test_cancelar_con_mas_de_dos_horas_no_es_tardio(): void
    {
        $this->assertFalse(P::esCancelacionTardia('2026-12-01', '07:00:00', $this->ahora('2026-12-01 04:59')));
        $this->assertTrue(P::esCancelacionTardia('2026-12-01', '07:00:00', $this->ahora('2026-12-01 05:01')));
        $this->assertTrue(P::esCancelacionTardia('2026-12-01', '07:00:00', $this->ahora('2026-12-01 08:00')));
    }

    public function test_no_asistio_se_marca_treinta_minutos_despues_del_inicio(): void
    {
        $this->assertFalse(P::debeMarcarNoAsistio('2026-12-01', '07:00:00', $this->ahora('2026-12-01 07:29')));
        $this->assertTrue(P::debeMarcarNoAsistio('2026-12-01', '07:00:00', $this->ahora('2026-12-01 07:30')));
    }

    public function test_limite_segun_membresia(): void
    {
        $this->assertSame(1, P::limiteDias('PASE_DIARIO', null, null));
        $this->assertSame(3, P::limiteDias('MEMBRESIA', 3, false));
        $this->assertNull(P::limiteDias('MEMBRESIA', 5, true));
        $this->assertNull(P::limiteDias('MEMBRESIA', null, false));
    }
}
