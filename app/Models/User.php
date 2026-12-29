<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['persona_id', 'name', 'email', 'password', 'cedula', 'usr_tipo', 'usr_estado', 'nombres', 'apellidos', 'email_verified_at', 'requiere_cambio_password', 'clave_temporal_expira_at'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected $table = 'seguridad.users';

    /** Al definir una clave propia deja de regir la temporal. */
    public const SIN_CLAVE_TEMPORAL = ['requiere_cambio_password' => false, 'clave_temporal_expira_at' => null];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'requiere_cambio_password' => 'boolean',
            'clave_temporal_expira_at' => 'datetime',
            'usr_tipo' => 'integer',
            'usr_estado' => 'integer',
        ];
    }
}
