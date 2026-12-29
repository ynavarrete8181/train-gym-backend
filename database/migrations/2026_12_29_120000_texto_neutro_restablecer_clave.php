<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** El enlace también lo pide la propia persona: el correo ya no afirma que fue un administrador. */
return new class extends Migration
{
    private const ANTES = 'Un administrador solicitó el restablecimiento de tu contraseña.';

    private const AHORA = 'Recibimos una solicitud para restablecer tu contraseña.';

    public function up(): void
    {
        $this->reemplazar(self::ANTES, self::AHORA);
    }

    public function down(): void
    {
        $this->reemplazar(self::AHORA, self::ANTES);
    }

    private function reemplazar(string $de, string $a): void
    {
        DB::update("UPDATE notificaciones.plantillas SET cuerpo_html = REPLACE(cuerpo_html, ?, ?), cuerpo_texto = REPLACE(cuerpo_texto, ?, ?), updated_at = ? WHERE codigo = 'RESTABLECIMIENTO_CLAVE'", [$de, $a, $de, $a, now()]);
    }
};
