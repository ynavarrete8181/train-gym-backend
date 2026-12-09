<?php

namespace Tests\Unit\Entrenamiento;

use App\Services\Entrenamiento\EntrenamientoServicio;
use PHPUnit\Framework\TestCase;

class CargaConIncrementoTest extends TestCase
{
    public function test_sube_kg_y_redondea_a_medio_kilo(): void
    {
        $this->assertSame(42.0, EntrenamientoServicio::cargaConIncremento('KG', 40, 5));
        $this->assertSame(21.0, EntrenamientoServicio::cargaConIncremento('KG', '20', 5));
    }

    public function test_porcentaje_rm_no_pasa_de_100(): void
    {
        $this->assertSame(87.5, EntrenamientoServicio::cargaConIncremento('PORCENTAJE_RM', 70, 25));
        $this->assertSame(100.0, EntrenamientoServicio::cargaConIncremento('PORCENTAJE_RM', 95, 10));
    }

    public function test_rpe_libre_y_sin_carga_no_cambian(): void
    {
        $this->assertSame(8.0, EntrenamientoServicio::cargaConIncremento('RPE', 8, 10));
        $this->assertNull(EntrenamientoServicio::cargaConIncremento('LIBRE', null, 10));
        $this->assertSame(50.0, EntrenamientoServicio::cargaConIncremento('KG', 50, 0));
    }
}
