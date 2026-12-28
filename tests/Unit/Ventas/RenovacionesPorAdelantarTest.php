<?php

namespace Tests\Unit\Ventas;

use App\Services\Membresias\DescuentoDeportistaServicio;
use App\Services\Membresias\EmisionCuotasServicio;
use App\Services\Seguridad\AlcanceOperativoService;
use App\Services\Ventas\RenovacionesPorAdelantarServicio;
use App\Services\Ventas\TurnoCajaServicio;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class RenovacionesPorAdelantarTest extends TestCase
{
    private function servicio(EmisionCuotasServicio $emision, array $disponibles): RenovacionesPorAdelantarServicio
    {
        $servicio = Mockery::mock(RenovacionesPorAdelantarServicio::class, [
            Mockery::mock(TurnoCajaServicio::class), Mockery::mock(AlcanceOperativoService::class),
            Mockery::mock(DescuentoDeportistaServicio::class), $emision,
        ])->makePartial();
        $servicio->shouldReceive('listar')->with(2)->andReturn(array_map(fn ($id) => ['cuota_id' => $id], $disponibles));

        return $servicio;
    }

    public function test_emite_una_sola_vez_cada_cuota_elegida(): void
    {
        $emision = Mockery::mock(EmisionCuotasServicio::class);
        $emision->shouldReceive('emitirAnticipada')->once()->with(7, 2)->andReturn(100);
        $emision->shouldReceive('emitirAnticipada')->once()->with(9, 2)->andReturn(101);

        $this->assertSame([100, 101], $this->servicio($emision, [7, 8, 9])->emitir([9, '7', 9], 2)->all());
    }

    public function test_no_emite_ninguna_si_una_ya_no_esta_disponible(): void
    {
        $emision = Mockery::mock(EmisionCuotasServicio::class);
        $emision->shouldNotReceive('emitirAnticipada');

        $this->expectException(ValidationException::class);
        $this->servicio($emision, [7])->emitir([7, 50], 2);
    }

    public function test_sin_turno_ni_cartera_no_lista_nada(): void
    {
        $turnos = Mockery::mock(TurnoCajaServicio::class);
        $turnos->shouldReceive('turnoAbiertoUsuario')->with(2)->andReturnNull();
        $alcance = Mockery::mock(AlcanceOperativoService::class);
        $alcance->shouldReceive('puedeGestionarCartera')->with(2)->andReturnFalse();

        $servicio = new RenovacionesPorAdelantarServicio($turnos, $alcance,
            Mockery::mock(DescuentoDeportistaServicio::class), Mockery::mock(EmisionCuotasServicio::class));
        $this->assertSame([], $servicio->listar(2));
    }
}
