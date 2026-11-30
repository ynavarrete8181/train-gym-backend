<?php

namespace App\Http\Controllers\Api\Ventas\App;

use App\Http\Controllers\Controller;
use App\Services\Ventas\VentaServicio;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MisFacturasController extends Controller
{
    public function __invoke(Request $request, VentaServicio $ventas): JsonResponse
    {
        $deportistaId = DB::table('clientes.deportistas')
            ->where('usuario_id', $request->user()->id)
            ->value('id');

        if (! $deportistaId) {
            return ApiResponse::exito('La cuenta no tiene un deportista vinculado.', []);
        }

        return ApiResponse::exito('Ventas y comprobantes personales consultados.', $ventas->facturasDelCliente((int) $deportistaId));
    }
}
