<?php

namespace App\Http\Controllers\Api\Entrenamiento\Web;

use App\Http\Controllers\Controller;
use App\Services\Entrenamiento\EvolucionRmServicio;
use App\Services\Equipo\AlcanceEntrenadorServicio;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PruebaRmControlador extends Controller
{
    public function __construct(
        private readonly EvolucionRmServicio $evolucion,
        private readonly AlcanceEntrenadorServicio $alcance,
    ) {}

    public function evolucion(Request $request, int $id): JsonResponse
    {
        $this->autorizar($request, $id);

        return ApiResponse::exito('Evolución del RM consultada.', $this->evolucion->consultar($id));
    }

    public function guardar(Request $request, int $id): JsonResponse
    {
        $this->autorizar($request, $id);
        $datos = $request->validate([
            'tipo' => 'required|in:INICIAL,PRUEBA',
            'fecha_registro' => 'required|date_format:Y-m-d|before_or_equal:'.now('America/Guayaquil')->toDateString(),
            'observaciones' => 'nullable|string|max:1000',
            'marcas' => 'required|array|min:1|max:30',
            'marcas.*.ejercicio_id' => 'required|integer|distinct|exists:pgsql.entrenamiento.ejercicios,id',
            'marcas.*.peso' => 'required|numeric|gt:0|lte:1000',
            'marcas.*.repeticiones' => 'nullable|integer|min:1|max:10',
        ], [
            'fecha_registro.before_or_equal' => 'La fecha no puede ser futura.',
            'marcas.*.peso.*' => 'El peso debe ser mayor que 0 y hasta 1000 kg.',
            'marcas.*.repeticiones.*' => 'Las repeticiones van de 1 a 10.',
            'marcas.required' => 'Escribe el peso de al menos un ejercicio.',
        ]);

        return ApiResponse::exito($datos['tipo'] === 'INICIAL' ? 'RM inicial guardado.' : 'Prueba de RM guardada.', $this->evolucion->guardar(
            $id, $datos['tipo'] === 'INICIAL', $datos['fecha_registro'], $datos['marcas'], $datos['observaciones'] ?? null
        ), [], 201);
    }

    private function autorizar(Request $request, int $id): void
    {
        abort_unless(DB::table('clientes.deportistas')->where('id', $id)->exists(), 404);
        $this->alcance->autorizar($request->user(), $id);
    }
}
