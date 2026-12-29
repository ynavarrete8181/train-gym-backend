<?php

namespace Tests\Unit\Entrenamiento;

use App\Services\Entrenamiento\EntrenamientoServicio;
use App\Services\Entrenamiento\EvolucionRmServicio;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class EvolucionRmTest extends TestCase
{
    public function test_el_rm_depende_de_como_se_tomo(): void
    {
        $this->assertSame(100.0, EntrenamientoServicio::calcularRm(['tipo_registro' => 'INICIAL', 'peso' => 100])['rm_estimado']);
        $this->assertSame(105.0, EntrenamientoServicio::calcularRm(['tipo_registro' => 'DIRECTO', 'peso' => 105])['rm_estimado']);
        $this->assertSame(116.67, EntrenamientoServicio::calcularRm(['tipo_registro' => 'ESTIMADO', 'peso' => 100, 'repeticiones' => 5])['rm_estimado']);
        $this->expectException(ValidationException::class);
        EntrenamientoServicio::calcularRm(['tipo_registro' => 'ESTIMADO', 'peso' => 100]);
    }

    public function test_la_pretemporada_se_mide_en_su_ultima_semana_y_queda_pendiente_al_terminar(): void
    {
        $prueba = fn (string $hoy, ?string $ultima = null): string => EvolucionRmServicio::ventanaPretemporada('2027-01-31', $hoy, $ultima)['estado'];

        $this->assertSame('FALTA', $prueba('2027-01-24'));
        $this->assertSame('TOCA', $prueba('2027-01-25', '2027-01-03'));
        $this->assertSame('TOCA', $prueba('2027-02-05', '2027-01-03'));
        $this->assertSame('HECHA', $prueba('2027-02-05', '2027-01-30'));
    }

    public function test_la_prueba_toca_en_la_ultima_semana_de_cada_mes(): void
    {
        $prueba = fn (string $hoy, ?string $ultima = null): array => EvolucionRmServicio::ventanaPrueba('2026-11-30', $hoy, $ultima);

        $this->assertSame(['mes' => 1, 'desde' => '2026-12-21', 'hasta' => '2026-12-27', 'estado' => 'FALTA'], $prueba('2026-12-20'));
        $this->assertSame('TOCA', $prueba('2026-12-21', '2026-11-30')['estado']);
        $this->assertSame('HECHA', $prueba('2026-12-27', '2026-12-22')['estado']);
        $this->assertSame(['mes' => 2, 'desde' => '2027-01-18', 'hasta' => '2027-01-24', 'estado' => 'FALTA'], $prueba('2026-12-28', '2026-12-22'));
    }
}
