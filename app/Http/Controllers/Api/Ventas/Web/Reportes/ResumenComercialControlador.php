<?php

namespace App\Http\Controllers\Api\Ventas\Web\Reportes;

use App\Http\Controllers\Controller;
use App\Services\Ventas\Reportes\ResumenComercialServicio;
use App\Services\Ventas\Reportes\Exportaciones\ResumenComercialExportacionServicio;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

class ResumenComercialControlador extends Controller
{
    public function __construct(
        private readonly ResumenComercialServicio $servicio,
        private readonly ResumenComercialExportacionServicio $exportacion,
    ) {
    }

    public function index(Request $request)
    {
        $filtros = $request->validate([
            'columnas' => 'nullable|array',
            'columnas.*' => 'nullable|array',
            'columnas.*.*' => 'nullable|string|max:255',
            'desde' => 'nullable|date',
            'hasta' => 'nullable|date|after_or_equal:desde',
            'sede_id' => 'nullable',
        ]);

        return ApiResponse::exito(
            'Resumen comercial consultado.',
            $this->servicio->consultar($filtros, (int) $request->user()->id),
        );
    }

    public function excel(Request $request)
    {
        $filtros = $request->validate([
            'columnas' => 'nullable|array',
            'columnas.*' => 'nullable|array',
            'columnas.*.*' => 'nullable|string|max:255',
            'desde' => 'nullable|date',
            'hasta' => 'nullable|date|after_or_equal:desde',
            'sede_id' => 'nullable',
        ]);

        return $this->exportacion->excel($filtros, (int) $request->user()->id);
    }

}
