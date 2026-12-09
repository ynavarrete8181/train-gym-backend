<?php

namespace Tests\Unit\Integraciones;

use App\Services\Integraciones\MetaWhatsAppServicio;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MetaWhatsAppServicioTest extends TestCase
{
    public static function telefonos(): array
    {
        return [
            'celular local' => ['0991234567', '593991234567'],
            'con espacios y +593' => ['+593 99 123 4567', '593991234567'],
            'sin cero inicial' => ['991234567', '593991234567'],
            'con 00 internacional' => ['00593991234567', '593991234567'],
            'otro país' => ['+34 612 345 678', '34612345678'],
            'fijo de Ecuador' => ['022123456', null],
            'muy corto' => ['12345', null],
            'vacío' => ['', null],
        ];
    }

    #[DataProvider('telefonos')]
    public function test_normaliza_el_telefono_a_formato_internacional(string $entrada, ?string $esperado): void
    {
        $this->assertSame($esperado, MetaWhatsAppServicio::normalizarTelefono($entrada));
    }
}
