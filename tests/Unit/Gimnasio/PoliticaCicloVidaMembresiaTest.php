<?php

namespace Tests\Unit\Gimnasio;

use App\Services\Membresias\PoliticaCicloVidaMembresia;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PoliticaCicloVidaMembresiaTest extends TestCase
{
    private PoliticaCicloVidaMembresia $politica;

    protected function setUp(): void
    {
        parent::setUp();
        $this->politica = new PoliticaCicloVidaMembresia();
    }

    public function test_intervalo_inclusivo_de_quince_dias_y_fin_ajustado(): void
    {
        $resultado = $this->politica->validarIntervalo('2026-11-15', '2026-11-29', '2026-11-02');
        $this->assertSame(15, $resultado['dias']);
        $this->assertSame('2026-12-15', $this->politica->calcularFinAjustado('2026-11-30', 15));
    }

    public function test_vacaciones_diciembre_diecisiete_dias_extienden_hasta_enero_diecisiete(): void
    {
        $intervalo = $this->politica->validarIntervalo('2026-12-15', '2026-12-31', '2026-11-02');
        $this->assertSame(17, $intervalo['dias']);
        $this->assertSame('2027-01-17', $this->politica->calcularFinAjustado('2026-12-31', $intervalo['dias']));
    }

    public function test_vacaciones_quince_dias_extienden_hasta_enero_quince(): void
    {
        $intervalo = $this->politica->validarIntervalo('2026-12-15', '2026-12-29', '2026-11-02');
        $this->assertSame(15, $intervalo['dias']);
        $this->assertSame('2027-01-15', $this->politica->calcularFinAjustado('2026-12-31', $intervalo['dias']));
    }

    public function test_regreso_anticipado_reconoce_solo_dias_efectivos(): void
    {
        $resultado = $this->politica->calcularRegreso(
            '2026-11-02', '2026-12-15', '2026-11-03'
        );
        $this->assertSame('2026-11-03', $resultado['fecha_regreso']);
        $this->assertSame('2026-11-02', $resultado['fecha_fin_real']);
        $this->assertSame(1, $resultado['dias_reconocidos']);
        $this->assertSame('2027-01-01', $this->politica->calcularFinAjustado(
            '2026-12-31', $resultado['dias_reconocidos']
        ));
    }

    public function test_regreso_diez_de_diciembre_reconoce_treinta_y_ocho_dias(): void
    {
        $resultado = $this->politica->calcularRegreso(
            '2026-11-02', '2026-12-15', '2026-12-10'
        );
        $this->assertSame('2026-12-09', $resultado['fecha_fin_real']);
        $this->assertSame(38, $resultado['dias_reconocidos']);
        $this->assertSame('2027-02-07', $this->politica->calcularFinAjustado(
            '2026-12-31', $resultado['dias_reconocidos']
        ));
    }

    public function test_regreso_el_mismo_dia_de_congelacion_no_procede(): void
    {
        $this->expectException(ValidationException::class);
        $this->politica->calcularRegreso('2026-11-02', '2026-12-15', '2026-11-02');
    }

    public function test_regreso_fuera_de_fecha_autorizada_no_procede(): void
    {
        $this->expectException(ValidationException::class);
        $this->politica->calcularRegreso('2026-11-02', '2026-12-15', '2026-12-17');
    }

    public function test_congelacion_retroactiva_rechazada(): void
    {
        $this->expectException(ValidationException::class);
        $this->politica->validarIntervalo('2026-10-20', '2026-11-10', '2026-11-02');
    }

    public function test_intervalo_invertido_rechazado(): void
    {
        $this->expectException(ValidationException::class);
        $this->politica->validarIntervalo('2026-11-20', '2026-11-10', '2026-11-02');
    }

    public function test_congelacion_requiere_membresia_activa(): void
    {
        $this->expectException(ValidationException::class);
        $this->politica->validarCongelacion('CANCELADA', 'TIEMPO', false, false);
    }

    public function test_no_se_permite_otra_congelacion_pendiente(): void
    {
        $this->expectException(ValidationException::class);
        $this->politica->validarCongelacion('ACTIVA', 'TIEMPO', true, false);
    }

    public function test_congelacion_de_facturacion_requiere_cuotas_programadas(): void
    {
        $this->expectException(ValidationException::class);
        $this->politica->validarCongelacion('ACTIVA', 'FACTURACION', false, false);
    }

    public function test_reactivacion_requiere_congelacion_vigente(): void
    {
        $this->expectException(ValidationException::class);
        $this->politica->validarReactivacion('ACTIVA', false);
    }

    public function test_cierre_requiere_motivo(): void
    {
        $this->expectException(ValidationException::class);
        $this->politica->validarCierre('ACTIVA', '   ');
    }

    public function test_politica_c_sugiere_facturacion_solo_si_hay_cuotas_pendientes(): void
    {
        $this->assertSame('FACTURACION', $this->politica->tipoSugerido(true, false));
        $this->assertSame('TIEMPO', $this->politica->tipoSugerido(true, true));
        $this->assertSame('TIEMPO', $this->politica->tipoSugerido(false, true));
    }

    public function test_validaciones_positivas_no_producen_efectos_colaterales(): void
    {
        $this->politica->validarCongelacion('ACTIVA', 'FACTURACION', false, true);
        $this->politica->validarReactivacion('CONGELADA', true);
        $this->politica->validarCierre('CONGELADA', 'Retiro voluntario');
        $this->assertTrue(true);
    }

    public function test_administracion_reconoce_hasta_siete_dias_atras(): void
    {
        $intervalo = $this->politica->validarIntervalo('2026-11-24', '2026-11-29', '2026-11-26', 7);
        $this->assertSame(6, $intervalo['dias']);
        $this->assertSame('2026-12-06', $this->politica->calcularFinAjustado('2026-11-30', $intervalo['dias']));
    }

    public function test_administracion_no_supera_siete_dias_atras(): void
    {
        $this->expectException(ValidationException::class);
        $this->politica->validarIntervalo('2026-11-18', '2026-11-29', '2026-11-26', 7);
    }

    public function test_pendiente_de_pago_solo_se_congela_con_excepcion_y_por_tiempo(): void
    {
        $this->politica->validarCongelacion('PENDIENTE_PAGO', 'TIEMPO', false, false, true);
        $this->expectException(ValidationException::class);
        $this->politica->validarCongelacion('PENDIENTE_PAGO', 'TIEMPO', false, false, false);
    }

    private const MESES = [
        ['numero' => 1, 'inicio' => '2026-11-23', 'fin' => '2026-12-22'],
        ['numero' => 2, 'inicio' => '2026-12-23', 'fin' => '2027-01-22'],
    ];

    #[\PHPUnit\Framework\Attributes\DataProvider('semanasCongeladas')]
    public function test_el_mes_por_cobrar_su_vencimiento_y_el_dia_de_pago_se_corren_juntos(string $inicio, string $fin, string $nuevo, string $finMes): void
    {
        $r = $this->politica->proyectarCalendario(self::MESES, $inicio, $fin, '2027-01-22', 23,
            ['numero_periodo' => 2, 'vencimiento' => '2026-12-23', 'saldo' => 60.0]);
        $this->assertSame(2, $r['periodo']['numero']);
        $this->assertTrue($r['mes_completo']);
        $this->assertSame([$nuevo, $finMes], [$r['periodo']['inicio_nuevo'], $r['periodo']['fin_nuevo']]);
        $this->assertSame($nuevo, $r['cuota_por_cobrar']['vencimiento_nuevo']);
        $this->assertSame((int) substr($nuevo, 8), $r['dia_pago_nuevo']);
    }

    public static function semanasCongeladas(): array
    {
        return [
            'lunes a viernes entre dos meses' => ['2026-12-21', '2026-12-25', '2026-12-28', '2027-01-27'],
            'semana completa entre dos meses' => ['2026-12-21', '2026-12-27', '2026-12-30', '2027-01-29'],
            'desde el inicio del mes nuevo' => ['2026-12-23', '2026-12-27', '2026-12-28', '2027-01-27'],
        ];
    }

    public function test_congelar_a_mitad_de_un_mes_pagado_solo_lo_alarga(): void
    {
        $r = $this->politica->proyectarCalendario([self::MESES[0]], '2026-12-01', '2026-12-05', '2026-12-22', 23);
        $this->assertFalse($r['mes_completo']);
        $this->assertSame(['2026-11-23', '2026-12-27'], [$r['periodo']['inicio_nuevo'], $r['periodo']['fin_nuevo']]);
        $this->assertSame('2026-12-28', $r['siguiente_mes']);
        $this->assertSame(28, $r['dia_pago_nuevo']);
        $this->assertNull($r['cuota_por_cobrar']);
    }

    public function test_con_cuota_ya_programada_el_cobro_conserva_su_fecha(): void
    {
        $r = $this->politica->proyectarCalendario(self::MESES, '2026-12-21', '2026-12-25', '2027-01-22', 23, null, '2026-12-23');
        $this->assertSame('2026-12-23', $r['cobro_programado']);
        $this->assertSame(23, $r['dia_pago_nuevo']);
    }
}
