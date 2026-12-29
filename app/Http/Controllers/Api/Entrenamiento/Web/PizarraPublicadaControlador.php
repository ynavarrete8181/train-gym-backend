<?php

namespace App\Http\Controllers\Api\Entrenamiento\Web;

use App\Http\Controllers\Controller;
use App\Services\Entrenamiento\PizarraPublicadaServicio;
use App\Services\Equipo\AlcanceEntrenadorServicio;
use App\Services\Seguridad\PermisoService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Rutinas modelo publicadas en la pizarra de una sede: todos las ven, las cambia quien planifica. */
class PizarraPublicadaControlador extends Controller
{
    public function __construct(private readonly PizarraPublicadaServicio $pizarra) {}

    public function mostrar(Request $request, PermisoService $permisos): JsonResponse
    {
        $datos = $request->validate(['sede_id' => 'required|integer|exists:pgsql.institucional.sedes,id_sede']);

        return ApiResponse::exito('Rutinas de la pizarra consultadas.', [
            'rutinas' => $this->pizarra->deSede((int) $datos['sede_id']),
            'puede_publicar' => $permisos->usuarioTieneAlgunaFuncion($request->user(), [AlcanceEntrenadorServicio::PLANIFICAR]),
        ]);
    }

    public function publicar(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'sede_id' => 'required|integer|exists:pgsql.institucional.sedes,id_sede',
            'plan_ids' => 'present|array|max:6',
            'plan_ids.*' => 'integer|distinct',
        ]);

        return ApiResponse::exito('Pizarra publicada.', [
            'rutinas' => $this->pizarra->publicar((int) $datos['sede_id'], array_map('intval', $datos['plan_ids']), (int) $request->user()->id),
        ]);
    }
}
