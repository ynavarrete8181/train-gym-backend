<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Auditoria\AuditoriaServicio;
use App\Services\Notificaciones\NotificacionUsuarioService;
use App\Services\Seguridad\ClaveTemporalService;
use App\Services\Seguridad\MenuService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ClaveTemporalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (['seguridad', 'personas', 'notificaciones'] as $esquema) {
            DB::statement("ATTACH DATABASE ':memory:' AS {$esquema}");
        }
        DB::statement('CREATE TABLE seguridad.users (id INTEGER PRIMARY KEY, name TEXT, nombres TEXT, apellidos TEXT, email TEXT, cedula TEXT, persona_id INTEGER, password TEXT, usr_tipo INTEGER, usr_estado INTEGER, email_verified_at TEXT, requiere_cambio_password INTEGER DEFAULT 0, clave_temporal_expira_at TEXT, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE seguridad.cpu_userrole (id_userrole INTEGER PRIMARY KEY, role TEXT, activo INTEGER)');
        DB::statement('CREATE TABLE seguridad.tokens_acceso (id INTEGER PRIMARY KEY AUTOINCREMENT, id_usuario INTEGER, nombre TEXT, token_hash TEXT, ultimo_uso_en TEXT, expira_en TEXT, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE personas.personas (id INTEGER PRIMARY KEY, identificacion TEXT)');
        DB::statement('CREATE TABLE notificaciones.notificaciones (id INTEGER PRIMARY KEY, usuario_id INTEGER, tipo TEXT)');
        DB::statement('CREATE TABLE notificaciones.tokens_activacion (id INTEGER PRIMARY KEY, usuario_id INTEGER, usado_at TEXT, invalidado_at TEXT, updated_at TEXT)');

        $auditoria = $this->mock(AuditoriaServicio::class);
        $auditoria->shouldReceive('registrar', 'registrarAcceso')->andReturnNull();

        DB::table('seguridad.cpu_userrole')->insert([
            ['id_userrole' => 1, 'role' => 'SUPERADMINISTRADOR', 'activo' => true],
            ['id_userrole' => 2, 'role' => 'ADMINISTRADOR', 'activo' => true],
            ['id_userrole' => 5, 'role' => 'DEPORTISTA', 'activo' => true],
        ]);
        foreach ([[1, 1, '1300000001'], [2, 2, '1300000002'], [3, 5, '1300000003']] as [$id, $rol, $cedula]) {
            DB::table('seguridad.users')->insert([
                'id' => $id, 'name' => "Usuario {$id}", 'email' => "u{$id}@example.test", 'cedula' => $cedula,
                'password' => Hash::make('ClaveAnterior1*'), 'usr_tipo' => $rol, 'usr_estado' => 1,
            ]);
        }
    }

    private function generar(int $usuario, int $actor): array
    {
        return app(ClaveTemporalService::class)->generar(User::findOrFail($usuario), User::findOrFail($actor));
    }

    private function entrar(string $clave): string
    {
        return $this->postJson('/api/base/auth/login', ['identificador' => '1300000003', 'password' => $clave])->assertOk()->json('datos.token');
    }

    public function test_habilita_la_cuenta_sin_correo_y_cierra_lo_anterior(): void
    {
        DB::table('notificaciones.notificaciones')->insert(['usuario_id' => 3, 'tipo' => 'INVITACION_USUARIO']);
        DB::table('notificaciones.tokens_activacion')->insert(['usuario_id' => 3]);
        DB::table('seguridad.tokens_acceso')->insert(['id_usuario' => 3, 'token_hash' => 'viejo']);

        $datos = $this->generar(3, 2);

        $this->assertMatchesRegularExpression('/^[a-hjkmnp-z2-9]{8}$/', $datos['clave']);
        $this->assertSame(0, DB::table('seguridad.tokens_acceso')->count());
        $this->assertNotNull(DB::table('notificaciones.tokens_activacion')->value('invalidado_at'));
        $usuario = User::findOrFail(3);
        $this->assertTrue($usuario->requiere_cambio_password);
        $this->assertTrue(Hash::check($datos['clave'], $usuario->password));
        $this->assertNotNull($usuario->email_verified_at);
    }

    public function test_con_clave_temporal_solo_puede_cambiarla_y_luego_entra_normal(): void
    {
        $this->mock(MenuService::class)->shouldReceive('obtenerMenuUsuario')->andReturn(collect());
        $clave = $this->generar(3, 2)['clave'];
        $this->withToken($this->entrar($clave));

        $this->getJson('/api/app/rutinas')->assertForbidden()->assertJsonPath('codigo', 'CAMBIO_CLAVE_REQUERIDO');
        $this->getJson('/api/base/seguridad/usuarios')->assertForbidden();
        $this->postJson('/api/auth/cambiar-password-temporal', ['password_actual' => $clave, 'password' => 'debil', 'password_confirmation' => 'debil'])->assertUnprocessable();
        $this->postJson('/api/auth/cambiar-password-temporal', ['password_actual' => $clave, 'password' => 'MiClave2026*', 'password_confirmation' => 'MiClave2026*'])->assertOk();

        $usuario = User::findOrFail(3);
        $this->assertFalse($usuario->requiere_cambio_password);
        $this->assertNull($usuario->clave_temporal_expira_at);
        $this->assertSame(1, DB::table('seguridad.tokens_acceso')->count());
        $this->postJson('/api/base/auth/login', ['identificador' => '1300000003', 'password' => $clave])->assertUnauthorized();
        $this->entrar('MiClave2026*');
    }

    public function test_vence_a_las_48_horas(): void
    {
        $clave = $this->generar(3, 2)['clave'];
        $this->travel(ClaveTemporalService::HORAS_VIGENCIA + 1)->hours();

        $this->postJson('/api/base/auth/login', ['identificador' => '1300000003', 'password' => $clave])
            ->assertUnprocessable()->assertJsonPath('errors.identificador.0', 'Tu clave temporal venció. Pide una nueva a un administrador.');
        $this->assertSame(0, DB::table('seguridad.tokens_acceso')->count());
    }

    public function test_un_administrador_no_puede_tomar_la_cuenta_raiz(): void
    {
        $this->expectException(ValidationException::class);
        $this->generar(1, 2);
    }

    public function test_nadie_se_la_genera_a_si_mismo(): void
    {
        $this->expectException(ValidationException::class);
        $this->generar(2, 2);
    }

    public function test_no_se_genera_para_una_cuenta_inactiva(): void
    {
        DB::table('seguridad.users')->where('id', 3)->update(['usr_estado' => 0]);
        $this->expectException(ValidationException::class);
        $this->generar(3, 1);
    }

    public function test_generarla_exige_sesion(): void
    {
        $this->postJson('/api/base/seguridad/usuarios/3/clave-temporal')->assertUnauthorized();
    }

    public function test_olvide_mi_clave_responde_igual_exista_o_no_la_cuenta(): void
    {
        $this->mock(NotificacionUsuarioService::class)->shouldReceive('solicitarEnlacePropio')->once()
            ->withArgs(fn (User $usuario): bool => $usuario->id === 3);

        $existe = $this->postJson('/api/base/auth/olvide-clave', ['identificador' => '1300000003'])->assertStatus(202)->json();
        $noExiste = $this->postJson('/api/base/auth/olvide-clave', ['identificador' => '1399999999'])->assertStatus(202)->json();
        $this->assertSame($existe, $noExiste);
        $this->postJson('/api/base/auth/olvide-clave', ['identificador' => 'hola'])->assertUnprocessable();
    }

    public function test_agotar_olvide_mi_clave_no_bloquea_el_login_de_la_misma_red(): void
    {
        $this->mock(MenuService::class)->shouldReceive('obtenerMenuUsuario')->andReturn(collect());
        foreach (range(1, 10) as $intento) {
            $this->postJson('/api/base/auth/olvide-clave', ['identificador' => '1399999999'])->assertStatus(202);
        }
        $this->postJson('/api/base/auth/olvide-clave', ['identificador' => '1399999999'])->assertTooManyRequests();

        $this->entrar('ClaveAnterior1*');
    }
}
