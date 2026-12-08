<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pase diario vendido a consumidor final (sin cliente registrado).
 *
 * Cada día vendido queda como una fila con su fecha de uso, la sede y un código propio.
 * No crea membresía: la venta sale a consumidor final. El código servirá para el acceso
 * (QR de un solo uso, válido ese día) cuando se conecte el torniquete; usado_at marca la entrada.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE TABLE IF NOT EXISTS ventas.pases_consumidor_final (
            id BIGSERIAL PRIMARY KEY,
            venta_id BIGINT NOT NULL REFERENCES ventas.ventas(id) ON DELETE CASCADE,
            plan_id BIGINT NOT NULL REFERENCES membresias.planes(id) ON DELETE RESTRICT,
            sede_id BIGINT NOT NULL,
            fecha_uso DATE NOT NULL,
            codigo VARCHAR(20) NOT NULL UNIQUE,
            precio NUMERIC(12,2) NOT NULL,
            usado_at TIMESTAMP NULL,
            created_by BIGINT NULL,
            created_at TIMESTAMP NULL,
            updated_at TIMESTAMP NULL
        )');
        DB::statement('CREATE INDEX IF NOT EXISTS pases_consumidor_final_venta_idx ON ventas.pases_consumidor_final(venta_id)');
        DB::statement('CREATE INDEX IF NOT EXISTS pases_consumidor_final_fecha_idx ON ventas.pases_consumidor_final(fecha_uso, sede_id)');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS ventas.pases_consumidor_final');
    }
};
