<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Integraciones\GmailOAuthService;
use App\Services\Notificaciones\NotificacionUsuarioService;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GmailOAuthTest extends TestCase
{
    private const ENVIO = 'https://www.googleapis.com/auth/gmail.send';

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement("ATTACH DATABASE ':memory:' AS integraciones");
        DB::statement('CREATE TABLE integraciones.proveedores (id INTEGER PRIMARY KEY, codigo TEXT, nombre TEXT, descripcion TEXT, url_base TEXT, tipo TEXT, verificar_ssl INTEGER, activo INTEGER, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE integraciones.credenciales (id INTEGER PRIMARY KEY, proveedor_id INTEGER, codigo TEXT, nombre TEXT, tipo_autenticacion TEXT, token_url TEXT, configuracion TEXT, activo INTEGER, datos_cifrados TEXT, created_by INTEGER, updated_by INTEGER, created_at TEXT, updated_at TEXT)');
        config(['services.gmail_api' => ['client_id' => 'x.apps.googleusercontent.com', 'client_secret' => 's', 'sender' => 'gym@example.test']]);
        Cache::put('gmail-oauth:estado', ['usuario_id' => 1]);
    }

    private function google(string $permisos): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'a', 'refresh_token' => 'r', 'scope' => $permisos]),
            'openidconnect.googleapis.com/*' => Http::response(['email' => 'gym@example.test']),
        ]);
    }

    public function test_no_guarda_la_conexion_sin_permiso_de_envio(): void
    {
        $this->google('openid email');
        try {
            app(GmailOAuthService::class)->completar('estado', 'codigo');
            $this->fail('Debió rechazar la conexión.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('marca la casilla', $e->getMessage());
        }
        $this->assertFalse(app(GmailOAuthService::class)->estado()['conectado']);
    }

    public function test_guarda_la_conexion_con_permiso_de_envio(): void
    {
        $this->google('openid '.self::ENVIO.' email');
        app(GmailOAuthService::class)->completar('estado', 'codigo');
        $this->assertTrue(app(GmailOAuthService::class)->estado()['conectado']);
    }

    public function test_un_envio_fallido_no_hace_esperar_para_pedir_otro(): void
    {
        DB::statement("ATTACH DATABASE ':memory:' AS notificaciones");
        DB::statement('CREATE TABLE notificaciones.notificaciones (id INTEGER PRIMARY KEY, usuario_id INTEGER, tipo TEXT, estado TEXT, created_at TEXT)');
        $servicio = $this->partialMock(NotificacionUsuarioService::class);
        $servicio->shouldReceive('solicitarRestablecimiento')->once()->andReturn(1);
        $usuario = (new User)->forceFill(['id' => 3]);
        $registro = ['usuario_id' => 3, 'tipo' => 'RESTABLECIMIENTO_CLAVE', 'created_at' => now()];

        DB::table('notificaciones.notificaciones')->insert($registro + ['estado' => 'ERROR']);
        $servicio->solicitarEnlacePropio($usuario);
        DB::table('notificaciones.notificaciones')->insert($registro + ['estado' => 'ENVIADA']);
        $servicio->solicitarEnlacePropio($usuario);
    }
}
