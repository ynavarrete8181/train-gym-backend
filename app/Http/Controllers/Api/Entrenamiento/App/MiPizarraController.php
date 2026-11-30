<?php

namespace App\Http\Controllers\Api\Entrenamiento\App;

use App\Http\Controllers\Controller;
use App\Services\Entrenamiento\EntrenamientoServicio;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Pizarra del día de la sede del cliente (la que el entrenador publica en la web). */
class MiPizarraController extends Controller
{
    public function __invoke(Request $request, EntrenamientoServicio $entrenamiento): JsonResponse
    {
        $deportistaId = DB::table('clientes.deportistas')->where('usuario_id', $request->user()->id)->value('id');
        if (! $deportistaId) {
            return ApiResponse::exito('La cuenta no tiene un deportista vinculado.', ['estado' => 'SIN_DEPORTISTA', 'pizarra' => null, 'ejercicios' => []]);
        }

        return ApiResponse::exito('Pizarra del día consultada.', $entrenamiento->pizarraDelDia((int) $deportistaId));
    }
}
