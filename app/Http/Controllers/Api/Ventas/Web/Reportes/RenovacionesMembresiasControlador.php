<?php

namespace App\Http\Controllers\Api\Ventas\Web\Reportes;

use App\Http\Controllers\Controller;
use App\Services\Ventas\Reportes\Exportaciones\RenovacionesMembresiasExportacionServicio;
use App\Services\Ventas\Reportes\RenovacionesMembresiasServicio;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

class RenovacionesMembresiasControlador extends Controller
{
    public function __construct(
        private readonly RenovacionesMembresiasServicio $servicio,
        private readonly RenovacionesMembresiasExportacionServicio $exportacion,
    ) {
    }

    private function reglas(): array
    {
        return [
            'columnas' => 'nullable|array',
            'columnas.*' => 'nullable|array',
            'columnas.*.*' => 'nullable|string|max:255',
            'busqueda' => 'nullable|string|max:120',
            'sede_id' => 'nullable',
            'situacion' => 'nullable|array',
            'situacion.*' => 'in:' . implode(',', RenovacionesMembresiasServicio::SITUACIONES),
            'proximos_7' => 'nullable|boolean',
        ];
    }

    public function index(Request $request)
    {
        $filtros = $request->validate($this->reglas() + [
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|in:5,10,25,50,100',
            'sin_opciones' => 'nullable|boolean',
        ]);
        $resultado = $this->servicio->consultar($filtros, (int) $request->user()->id);

        return ApiResponse::exito('Reporte de renovaciones de membresías consultado.', $resultado['datos'], $resultado['meta']);
    }

    public function excel(Request $request)
    {
        return $this->exportacion->excel($request->validate($this->reglas()), (int) $request->user()->id);
    }
}
