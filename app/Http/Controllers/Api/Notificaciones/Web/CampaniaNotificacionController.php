<?php

namespace App\Http\Controllers\Api\Notificaciones\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Notificaciones\GuardarCampaniaRequest;
use App\Models\User;
use App\Services\Notificaciones\CampaniaNotificacionService;
use App\Services\Notificaciones\ConsultaComunicadosService;
use App\Services\Notificaciones\NotificacionUsuarioService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CampaniaNotificacionController extends Controller
{
    public function __construct(
        private readonly CampaniaNotificacionService $service,
        private readonly NotificacionUsuarioService $notificacionUsuarioService,
        private readonly ConsultaComunicadosService $consultas,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $q = $this->consultas->listarCampanias($request->estado, $request->boolean('historial'), $this->porPagina($request));

        return ApiResponse::exito('Campañas consultadas.', $q);
    }

    public function historialGeneral(Request $request): JsonResponse
    {
        $historial = $this->consultas->historialGeneral($request->tipo, $request->estado, $this->porPagina($request));

        return ApiResponse::exito('Historial general consultado.', $historial);
    }

    public function historialDetalle(string $tipo, int $id): JsonResponse
    {
        if ($tipo === 'ACCESO') {
            $detalle = $this->consultas->detalleAcceso($id);
            abort_unless($detalle, 404, 'La invitación no existe.');

            return ApiResponse::exito('Detalle de invitación consultado.', $detalle);
        }

        abort_unless($tipo === 'COMUNICADO', 404, 'Tipo de notificación no válido.');
        $detalle = $this->consultas->detalleComunicado($id);
        abort_unless($detalle, 404, 'El comunicado no existe.');

        return ApiResponse::exito('Detalle de comunicado consultado.', $detalle);
    }

    public function reenviarAcceso(Request $request, int $id): JsonResponse
    {
        $notificacion = $this->consultas->notificacion($id);
        abort_unless($notificacion?->usuario_id, 404, 'La invitación o su usuario ya no están disponibles.');
        $usuario = User::findOrFail($notificacion->usuario_id);
        $nuevoId = $notificacion->tipo === 'RESTABLECIMIENTO_CLAVE'
            ? $this->notificacionUsuarioService->solicitarRestablecimiento($usuario, $request->user()?->id)
            : $this->notificacionUsuarioService->solicitar($usuario, $request->user()?->id, true);

        return ApiResponse::exito('Se generó una invitación nueva con un enlace de activación nuevo.', ['notificacion_id' => $nuevoId], codigo: 202);
    }

    public function duplicarComunicado(Request $request, int $id): JsonResponse
    {
        $nuevoId = $this->service->duplicar($id, $request->user()?->id);

        return ApiResponse::exito('Se creó un borrador independiente a partir del comunicado.', ['campania_id' => $nuevoId], codigo: 201);
    }

    public function catalogos(): JsonResponse
    {
        return ApiResponse::exito('Catálogos consultados.', $this->consultas->catalogos());
    }

    public function subirImagenApp(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'imagen' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $ruta = $datos['imagen']->store('comunicaciones-app', 'public');
        abort_unless($ruta, 500, 'No se pudo almacenar la imagen.');

        return ApiResponse::exito('Imagen cargada correctamente.', [
            'ruta' => $ruta,
            'nombre' => $datos['imagen']->getClientOriginalName(),
            'url' => $request->getSchemeAndHttpHost().'/storage/'.$ruta,
        ], codigo: 201);
    }

    public function vistaPrevia(Request $request): JsonResponse
    {
        $d = $request->validate($this->reglasCriterios() + [
            'canales' => ['required', 'array'],
            'canales.interno' => ['required', 'boolean'],
            'canales.correo' => ['required', 'boolean'],
            'canales.push' => ['required', 'boolean'],
            'canales.app' => ['sometimes', 'boolean'],
        ]);
        $destinatarios = $this->service->resolver($d['criterios'], $d['canales']);

        return ApiResponse::exito('Destinatarios calculados.', ['total' => $destinatarios->count(), 'muestra' => $destinatarios->take(10)->values()]);
    }

    public function store(GuardarCampaniaRequest $request): JsonResponse
    {
        $d = $request->validated();
        $cc = collect($d['correos_cc'] ?? [])->map(fn ($v) => mb_strtolower(trim($v)))->unique();
        $cco = collect($d['correos_cco'] ?? [])->map(fn ($v) => mb_strtolower(trim($v)))->reject(fn ($v) => $cc->contains($v))->unique();
        $d['correos_cc'] = $cc->values()->all();
        $d['correos_cco'] = $cco->values()->all();
        $id = $this->service->crear($d, $request->user()?->id);

        return ApiResponse::exito('Campaña creada como borrador.', $this->consultas->campania($id), codigo: 201);
    }

    public function update(GuardarCampaniaRequest $request, int $id): JsonResponse
    {
        $d = $request->validated();
        $this->service->actualizarBorrador($id, $d);

        return ApiResponse::exito('Borrador actualizado correctamente.', $this->consultas->campania($id));
    }

    public function show(int $id): JsonResponse
    {
        $campania = $this->consultas->campania($id);
        abort_unless($campania, 404, 'La campaña no existe.');
        $destinatarios = $this->consultas->destinatarios($id);

        return ApiResponse::exito('Detalle consultado.', compact('campania', 'destinatarios'));
    }

    public function enviar(int $id): JsonResponse
    {
        $this->service->enviar($id);

        return ApiResponse::exito('La campaña fue enviada a procesamiento.');
    }

    public function destroy(int $id): JsonResponse
    {
        $campania = $this->consultas->campania($id);
        abort_unless($campania, 404, 'La campaña no existe.');
        if ($campania->estado !== 'BORRADOR') {
            return ApiResponse::error('Solo se pueden eliminar comunicados en borrador.');
        }

        $this->consultas->eliminarBorrador($id);

        return ApiResponse::exito('Borrador eliminado correctamente.');
    }

    public function reenviarErrores(int $id): JsonResponse
    {
        $this->service->enviar($id, true);

        return ApiResponse::exito('Los envíos con error fueron enviados nuevamente a procesamiento.');
    }

    private function porPagina(Request $request): int
    {
        return min(100, max(5, (int) $request->input('per_page', 10)));
    }

    private function reglasCriterios(): array
    {
        return [
            'criterios' => ['required', 'array'],
            'criterios.todos' => ['nullable', 'boolean'],
            'criterios.usuarios' => ['nullable', 'array'],
            'criterios.usuarios.*' => ['integer'],
            'criterios.roles' => ['nullable', 'array'],
            'criterios.roles.*' => ['integer'],
            'criterios.sedes' => ['nullable', 'array'],
            'criterios.sedes.*' => ['integer'],
            'criterios.unidades' => ['nullable', 'array'],
            'criterios.unidades.*' => ['integer'],
            'criterios.carreras_areas' => ['nullable', 'array'],
            'criterios.carreras_areas.*' => ['integer'],
            'criterios.externos' => ['nullable', 'array'],
            'criterios.externos.*.nombre' => ['nullable', 'string', 'max:180'],
            'criterios.externos.*.correo' => ['required_with:criterios.externos', 'email', 'max:255'],
            'criterios.vinculaciones' => ['nullable', 'array'],
            'criterios.vinculaciones.*' => [Rule::in(['ESTUDIANTE', 'DOCENTE', 'ADMINISTRATIVO', 'SIN_CLASIFICAR'])],
        ];
    }
}
