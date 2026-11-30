<?php

namespace App\Http\Controllers\Api\Ventas\Web\Reportes;

use App\Http\Controllers\Controller;
use App\Services\Ventas\Reportes\MembresiasPorVencerServicio;
use App\Services\Ventas\Reportes\Exportaciones\MembresiasPorVencerExportacionServicio;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

class MembresiasPorVencerControlador extends Controller
{
    public function __construct(
        private readonly MembresiasPorVencerServicio $servicio,
        private readonly MembresiasPorVencerExportacionServicio $exportacion,
    ) {
    }

    public function index(Request $request)
    {
        $filtros = $request->validate([
            'columnas' => 'nullable|array',
            'columnas.*' => 'nullable|array',
            'columnas.*.*' => 'nullable|string|max:255',
            'busqueda' => 'nullable|string|max:120',
            'vence_desde' => 'nullable|date',
            'vence_hasta' => 'nullable|date|after_or_equal:vence_desde',
            'sede_id' => 'nullable',
            'renovable' => 'nullable',
            'situacion' => 'nullable|in:AUTOMATICA,DEUDA,MANUAL',
            'proximos_7' => 'nullable|boolean',
            'estado_periodo' => 'nullable',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|in:5,10,25,50',
        ]);

        $resultado = $this->servicio->consultar($filtros, (int) $request->user()->id);

        return ApiResponse::exito(
            'Reporte de membresías por vencer consultado.',
            $resultado['datos'],
            $resultado['meta'],
        );
    }

    public function excel(Request $request)
    {
        $filtros = $request->validate([
            'columnas' => 'nullable|array',
            'columnas.*' => 'nullable|array',
            'columnas.*.*' => 'nullable|string|max:255',
            'busqueda' => 'nullable|string|max:120',
            'vence_desde' => 'nullable|date',
            'vence_hasta' => 'nullable|date|after_or_equal:vence_desde',
            'sede_id' => 'nullable',
            'renovable' => 'nullable',
            'situacion' => 'nullable|in:AUTOMATICA,DEUDA,MANUAL',
            'proximos_7' => 'nullable|boolean',
            'estado_periodo' => 'nullable',
        ]);

        return $this->exportacion->excel($filtros, (int) $request->user()->id);
    }

}
