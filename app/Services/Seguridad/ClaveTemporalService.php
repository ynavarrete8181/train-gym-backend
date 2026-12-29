<?php

namespace App\Services\Seguridad;

use App\Models\User;
use App\Services\Concerns\RegistraAuditoria;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Clave temporal que un administrador entrega en persona, sin depender del correo.
 * Se devuelve una sola vez (solo se guarda su hash) y nunca queda en la auditoría.
 */
class ClaveTemporalService
{
    use RegistraAuditoria;

    public const HORAS_VIGENCIA = 48;

    private const LARGO = 8;

    // Sin 0/o, 1/l/i ni símbolos: se dicta fácil y ningún teclado cambia un carácter.
    private const LETRAS = 'abcdefghjkmnpqrstuvwxyz23456789';

    private const ROLES_RAIZ = ['ROOT', 'SUPERADMINISTRADOR'];

    /** @return array{clave: string, expira: string} */
    public function generar(User $usuario, User $actor): array
    {
        $this->validar($usuario, $actor);

        $clave = $this->aleatoria();
        $expira = now()->addHours(self::HORAS_VIGENCIA);

        DB::transaction(function () use ($usuario, $clave, $expira): void {
            $usuario->update([
                'password' => Hash::make($clave),
                'requiere_cambio_password' => true,
                'clave_temporal_expira_at' => $expira,
                // El administrador habilita la cuenta: ya no espera la invitación por correo.
                'email_verified_at' => $usuario->email_verified_at ?? now(),
            ]);
            DB::table('seguridad.tokens_acceso')->where('id_usuario', $usuario->id)->delete();
            DB::table('notificaciones.tokens_activacion')->where('usuario_id', $usuario->id)->whereNull('usado_at')->whereNull('invalidado_at')
                ->update(['invalidado_at' => now(), 'updated_at' => now()]);
            $this->auditar('seguridad', 'ACTUALIZAR', 'seguridad.users', $usuario->id, null, null, 'Clave temporal generada por un administrador.');
        });

        return ['clave' => $clave, 'expira' => $expira->toIso8601String()];
    }

    private function validar(User $usuario, User $actor): void
    {
        if ((int) $usuario->id === (int) $actor->id) {
            throw ValidationException::withMessages(['usuario' => 'Para tu propia cuenta usa «Cambiar mi contraseña».']);
        }
        if ((int) $usuario->usr_estado !== 1) {
            throw ValidationException::withMessages(['usuario' => 'Activa la cuenta antes de generar una clave temporal.']);
        }
        // Quien ve la clave podría entrar con ella: una cuenta raíz solo la restablece otra cuenta raíz.
        if ($this->esRaiz($usuario) && ! $this->esRaiz($actor)) {
            throw ValidationException::withMessages(['usuario' => 'Solo un superadministrador puede generar la clave temporal de esta cuenta.']);
        }
    }

    private function esRaiz(User $usuario): bool
    {
        $rol = DB::table('seguridad.cpu_userrole')->where('id_userrole', $usuario->usr_tipo)->value('role');

        return in_array(mb_strtoupper(trim((string) $rol)), self::ROLES_RAIZ, true);
    }

    private function aleatoria(): string
    {
        return implode('', array_map(fn (): string => self::LETRAS[random_int(0, strlen(self::LETRAS) - 1)], range(1, self::LARGO)));
    }
}
