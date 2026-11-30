<?php

namespace App\Http\Controllers\Api\Membresias\App;

use App\Http\Controllers\Controller;
use App\Services\Membresias\PlanServicio;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PlanesDisponiblesController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        // Catálogo de lectura para usuarios autenticados: no concede permisos
        // de administración ni permite consultar contratos de otros clientes.
        $items = app(PlanServicio::class)->catalogoParaApp();

        return ApiResponse::exito('Planes disponibles consultados.', $items);
    }
}
