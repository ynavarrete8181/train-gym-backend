<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Comprobantes por WhatsApp (API oficial de Meta).
 *
 * - Registra el proveedor, el servicio (inactivo hasta configurarlo) y un perfil de
 *   credenciales vacío. Los valores secretos se cargan desde Integraciones, cifrados.
 * - Cada envío queda en ventas.comprobante_envios con su canal y el estado que informa
 *   Meta (enviado, entregado, leído o error).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE ventas.comprobante_envios ADD COLUMN IF NOT EXISTS canal VARCHAR(20) NOT NULL DEFAULT 'CORREO'");
        DB::statement('ALTER TABLE ventas.comprobante_envios ADD COLUMN IF NOT EXISTS telefono_destino VARCHAR(20) NULL');
        DB::statement('ALTER TABLE ventas.comprobante_envios ADD COLUMN IF NOT EXISTS mensaje_id VARCHAR(150) NULL');
        DB::statement('ALTER TABLE ventas.comprobante_envios ADD COLUMN IF NOT EXISTS entregado_at TIMESTAMP NULL');
        DB::statement('ALTER TABLE ventas.comprobante_envios ADD COLUMN IF NOT EXISTS leido_at TIMESTAMP NULL');
        DB::statement('ALTER TABLE ventas.comprobante_envios ALTER COLUMN correo_destino DROP NOT NULL');
        DB::statement('CREATE INDEX IF NOT EXISTS comprobante_envios_mensaje_idx ON ventas.comprobante_envios(mensaje_id)');

        $proveedorId = DB::table('integraciones.proveedores')->where('codigo', 'META_WHATSAPP')->value('id')
            ?? DB::table('integraciones.proveedores')->insertGetId([
                'codigo' => 'META_WHATSAPP', 'nombre' => 'WhatsApp de Meta',
                'descripcion' => 'API oficial de WhatsApp Business para enviar comprobantes a los clientes.',
                'url_base' => 'https://graph.facebook.com', 'activo' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);

        $credencialId = DB::table('integraciones.credenciales')->where('codigo', 'META_WHATSAPP')->value('id')
            ?? DB::table('integraciones.credenciales')->insertGetId([
                'proveedor_id' => $proveedorId, 'codigo' => 'META_WHATSAPP', 'nombre' => 'WhatsApp de Meta',
                'tipo_autenticacion' => 'BEARER_TOKEN', 'configuracion' => json_encode([]),
                'datos_cifrados' => Crypt::encryptString(json_encode([])), 'activo' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);

        if (! DB::table('integraciones.servicios')->where('codigo', 'WHATSAPP_COMPROBANTE')->exists()) {
            DB::table('integraciones.servicios')->insert([
                'proveedor_id' => $proveedorId, 'credencial_id' => $credencialId,
                'codigo' => 'WHATSAPP_COMPROBANTE', 'nombre' => 'Enviar comprobante por WhatsApp',
                'endpoint' => '/{version}/{phone_number_id}/messages', 'metodo' => 'POST',
                'tipo_autenticacion' => 'BEARER_TOKEN', 'headers' => json_encode([]),
                'timeout_segundos' => 30, 'reintentos' => 1,
                'configuracion' => json_encode(['version' => 'v23.0', 'plantilla' => 'comprobante_pago', 'idioma' => 'es']),
                // Inactivo hasta que se carguen las credenciales y se pruebe la conexión.
                'activo' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('integraciones.servicios')->where('codigo', 'WHATSAPP_COMPROBANTE')->delete();
        DB::table('integraciones.credenciales')->where('codigo', 'META_WHATSAPP')->delete();
        DB::table('integraciones.proveedores')->where('codigo', 'META_WHATSAPP')->delete();
        DB::statement('DROP INDEX IF EXISTS ventas.comprobante_envios_mensaje_idx');
        foreach (['leido_at', 'entregado_at', 'mensaje_id', 'telefono_destino', 'canal'] as $columna) {
            if (Schema::hasColumn('ventas.comprobante_envios', $columna)) {
                DB::statement("ALTER TABLE ventas.comprobante_envios DROP COLUMN {$columna}");
            }
        }
    }
};
