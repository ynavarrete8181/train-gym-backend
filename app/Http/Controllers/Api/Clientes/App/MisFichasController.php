<?php

namespace App\Http\Controllers\Api\Clientes\App;

use App\Http\Controllers\Controller;
use App\Services\Clientes\ValoracionServicio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Fichas (medidas corporales) del cliente autenticado en la app. */
class MisFichasController extends Controller
{
    public function fichas(Request $request): JsonResponse
    {
        $id = $this->deportistaId($request);
        // Lo que el personal registra en Clientes → Progreso (Valoraciones), más el Progreso físico anterior.
        $datos = $id ? app(ValoracionServicio::class)->fichasParaCliente($id) : ['ficha' => null, 'evaluaciones' => []];

        return response()->json(['data' => $datos]);
    }

    private function deportistaId(Request $request): ?int
    {
        $id = DB::table('clientes.deportistas')->where('usuario_id', $request->user()->id)->value('id');

        return $id ? (int) $id : null;
    }
}
