<?php

namespace App\Http\Controllers\Api\Entrenamiento\App;

use App\Http\Controllers\Controller;
use App\Services\Entrenamiento\RutinaDeportistaServicio;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MiRutinaController extends Controller
{
    public function __invoke(Request $request, RutinaDeportistaServicio $rutinas): JsonResponse
    {
        $datos = $request->validate([
            'semana' => 'nullable|integer|min:1|max:52',
            'dia' => 'nullable|string|in:LUNES,MARTES,MIERCOLES,JUEVES,VIERNES,SABADO,DOMINGO',
            // Rutina elegida entre las «opciones»; 0 es la pizarra escrita a mano para hoy.
            'plan_id' => 'nullable|integer|min:0',
        ]);

        $deportistaId = DB::table('clientes.deportistas')->where('usuario_id', $request->user()->id)->value('id');
        $rutina = $deportistaId
            ? $rutinas->consultar((int) $deportistaId, isset($datos['semana']) ? (int) $datos['semana'] : null, $datos['dia'] ?? null,
                isset($datos['plan_id']) ? (int) $datos['plan_id'] : null)
            : $rutinas->vacio('SIN_DEPORTISTA', 'La cuenta no tiene un deportista vinculado.');

        return ApiResponse::exito($rutina['mensaje'] ?? 'Rutina del deportista consultada.', $rutina);
    }
}
