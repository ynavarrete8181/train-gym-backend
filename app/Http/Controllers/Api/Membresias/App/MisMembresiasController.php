<?php

namespace App\Http\Controllers\Api\Membresias\App;

use App\Http\Controllers\Controller;
use App\Services\Membresias\MembresiaServicio;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MisMembresiasController extends Controller
{
    public function __construct(private readonly MembresiaServicio $membresias) {}

    public function __invoke(Request $request): JsonResponse
    {
        $deportista = DB::table('clientes.deportistas')
            ->where('usuario_id', $request->user()->id)
            ->first(['id']);

        if (! $deportista) {
            return ApiResponse::exito('No existe una ficha de deportista vinculada a esta cuenta.', []);
        }

        $ids = DB::table('membresias.membresias')
            ->where('deportista_id', $deportista->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(50)
            ->pluck('id');

        $datos = $ids->map(fn ($id) => $this->membresias->resumenParaCliente((int) $id))->filter()->values()->all();

        return ApiResponse::exito('Asignaciones de membresía consultadas.', $datos);
    }
}
