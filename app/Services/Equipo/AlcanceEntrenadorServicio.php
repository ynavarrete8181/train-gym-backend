<?php

namespace App\Services\Equipo;

use App\Models\User;
use App\Services\Seguridad\PermisoService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A qué deportistas llega un entrenador: quien planifica ve a todos; quien solo
 * ejecuta, a los que tiene asignados. Los demás roles no tienen este límite.
 */
class AlcanceEntrenadorServicio
{
    public const PLANIFICAR = 'ENTRENAMIENTO-PLANIFICACION';

    public function __construct(private readonly PermisoService $permisos) {}

    public function veTodos(User $usuario): bool
    {
        $rol = DB::table('seguridad.cpu_userrole')->where('id_userrole', $usuario->usr_tipo)->value('role');

        return $rol !== 'ENTRENADOR' || $this->permisos->usuarioTieneAlgunaFuncion($usuario, [self::PLANIFICAR]);
    }

    public function autorizar(User $usuario, int $deportistaId): void
    {
        abort_unless(
            $this->veTodos($usuario) || $this->asignaciones($usuario)->where('a.deportista_id', $deportistaId)->exists(),
            403,
            'Este deportista no está asignado a ti.'
        );
    }

    /** Limita un listado a los deportistas que el usuario puede ver. */
    public function limitar(Builder $consulta, User $usuario, string $columnaDeportista): void
    {
        if (! $this->veTodos($usuario)) {
            $consulta->whereIn($columnaDeportista, $this->asignaciones($usuario)->select('a.deportista_id'));
        }
    }

    private function asignaciones(User $usuario): Builder
    {
        return DB::table('entrenamiento.asignaciones_entrenador_cliente as a')
            ->join('entrenamiento.entrenadores as e', 'e.id', '=', 'a.entrenador_id')
            ->where('e.usuario_id', $usuario->id)
            ->where('a.estado', 'ACTIVO');
    }
}
