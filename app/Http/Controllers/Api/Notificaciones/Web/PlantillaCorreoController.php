<?php

namespace App\Http\Controllers\Api\Notificaciones\Web;

use App\Http\Controllers\Controller;
use App\Services\Notificaciones\PlantillaCorreoService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PlantillaCorreoController extends Controller
{
    public function __construct(private readonly PlantillaCorreoService $plantillas) {}

    public function index(): JsonResponse
    {
        return ApiResponse::exito('Plantillas consultadas.', $this->plantillas->listar());
    }

    public function eventos(): JsonResponse
    {
        return ApiResponse::exito('Eventos consultados.', $this->plantillas->eventos());
    }

    public function guardar(Request $request, ?int $id = null): JsonResponse
    {
        $d = $request->validate(['nombre' => ['required', 'string', 'max:160'], 'tipo' => ['required', Rule::in(['COMUNICADO', 'ACCESO', 'RESTABLECIMIENTO', 'AUTOMATICA'])], 'evento_codigo' => ['nullable', 'string', 'max:100'], 'predeterminada' => ['nullable', 'boolean'], 'asunto' => ['required', 'string', 'max:255'], 'cuerpo_html' => ['required', 'string'], 'cuerpo_texto' => ['nullable', 'string'], 'variables' => ['nullable', 'array'], 'variables.*' => ['string', 'max:80'], 'activo' => ['required', 'boolean']]);

        return ApiResponse::exito('Plantilla guardada.', $this->plantillas->guardar($d, $id));
    }

    public function vistaPrevia(Request $request): JsonResponse
    {
        $d = $request->validate(['asunto' => ['required', 'string'], 'cuerpo_html' => ['required', 'string'], 'cuerpo_texto' => ['nullable', 'string'], 'variables' => ['nullable', 'array']]);

        return ApiResponse::exito('Vista previa generada.', $this->plantillas->vistaPrevia($d));
    }
}
