<?php

namespace Tests\Unit\Entrenamiento;

use App\Services\Entrenamiento\EntrenamientoServicio as Servicio;
use Tests\TestCase;

class SemanaYBarraTest extends TestCase
{
    public function test_todo_el_grupo_va_en_la_misma_semana_y_cambia_los_lunes(): void
    {
        // Empezó un miércoles: el lunes siguiente ya es la semana 2.
        $semana = fn (string $hoy): int => Servicio::semanaDelGrupo('2026-12-02', 4, $hoy);

        $this->assertSame(1, $semana('2026-11-20'));
        $this->assertSame(1, $semana('2026-12-06'));
        $this->assertSame(2, $semana('2026-12-07'));
        $this->assertSame(4, $semana('2026-12-27'));
        $this->assertSame(1, $semana('2026-12-28'));
    }

    public function test_la_carga_con_barra_se_puede_armar_y_no_baja_de_la_barra(): void
    {
        $this->assertSame(60.0, Servicio::cargaArmable(60.0, true, 'PORCENTAJE_RM'));
        $this->assertSame(55.0, Servicio::cargaArmable(56.0, true, 'PORCENTAJE_RM'));
        $this->assertSame(20.0, Servicio::cargaArmable(12.0, true, 'PORCENTAJE_RM'));
        $this->assertSame(12.5, Servicio::cargaArmable(12.0, true, 'KG'));
        $this->assertSame(12.0, Servicio::cargaArmable(12.0, false, 'PORCENTAJE_RM'));
        $this->assertNull(Servicio::cargaArmable(null, true, 'PORCENTAJE_RM'));

        $barra = app(Servicio::class)->armadoBarra(60.0);
        $this->assertSame([20.0, [['peso' => 20, 'cantidad' => 1]]], [$barra['barra_kg'], $barra['discos_por_lado']]);
    }
}
