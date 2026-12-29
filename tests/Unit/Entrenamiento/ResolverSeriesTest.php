<?php

namespace Tests\Unit\Entrenamiento;

use App\Services\Entrenamiento\EntrenamientoServicio;
use PHPUnit\Framework\TestCase;

class ResolverSeriesTest extends TestCase
{
    public function test_series_distintas_se_guardan_con_detalle_y_resumen(): void
    {
        [$fila, $detalle] = EntrenamientoServicio::resolverSeries(['tipo_carga' => 'PORCENTAJE_RM', 'series' => 1, 'series_detalle' => [
            ['repeticiones' => '7', 'carga' => 60], ['repeticiones' => '5', 'carga' => 70], ['repeticiones' => '3', 'carga' => 80],
        ]]);

        $this->assertSame([3, '7, 5, 3', 60.0], [$fila['series'], $fila['repeticiones'], $fila['carga_objetivo']]);
        $this->assertSame([60.0, 70.0, 80.0], array_column($detalle, 'carga'));
        $this->assertArrayNotHasKey('series_detalle', $fila);
    }

    public function test_series_iguales_quedan_solo_en_la_fila(): void
    {
        [$fila, $detalle] = EntrenamientoServicio::resolverSeries(['tipo_carga' => 'KG', 'series_detalle' => [
            ['repeticiones' => '10', 'carga' => 20], ['repeticiones' => ' 10 ', 'carga' => '20'],
        ]]);

        $this->assertNull($detalle);
        $this->assertSame([2, '10', 20.0], [$fila['series'], $fila['repeticiones'], $fila['carga_objetivo']]);
    }

    public function test_libre_no_guarda_carga_y_el_resumen_cabe_en_la_columna(): void
    {
        [$fila, $detalle] = EntrenamientoServicio::resolverSeries(['tipo_carga' => 'LIBRE', 'series_detalle' => array_map(
            fn (int $n): array => ['repeticiones' => "{$n} por lado", 'carga' => 50], range(1, 20))]);

        $this->assertNull($detalle[0]['carga']);
        $this->assertLessThanOrEqual(50, mb_strlen($fila['repeticiones']));
    }

    public function test_sin_detalle_la_fila_no_cambia(): void
    {
        $this->assertSame([['tipo_carga' => 'KG', 'series' => 4], null], EntrenamientoServicio::resolverSeries(['tipo_carga' => 'KG', 'series' => 4, 'series_detalle' => null]));
    }
}
