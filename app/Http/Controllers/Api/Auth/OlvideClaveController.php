<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Services\Notificaciones\NotificacionUsuarioService;
use App\Services\Seguridad\AuthService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** «¿Olvidaste tu contraseña?»: la respuesta es la misma exista o no la cuenta. */
class OlvideClaveController extends Controller
{
    public function __invoke(Request $request, AuthService $auth, NotificacionUsuarioService $notificaciones): JsonResponse
    {
        $datos = $request->validate([
            'identificador' => ['required', 'string', 'max:160', 'regex:'.AuthService::PATRON_IDENTIFICADOR],
        ], [
            'identificador.required' => 'Escribe tu cédula o tu correo.',
            'identificador.regex' => 'Escribe una cédula o un correo válido.',
        ]);

        if ($usuario = $auth->cuentaActiva($datos['identificador'])) {
            try {
                $notificaciones->solicitarEnlacePropio($usuario);
            } catch (\Throwable $e) {
                report($e); // La respuesta no debe revelar si la cuenta existe.
            }
        }

        return ApiResponse::exito('Si los datos corresponden a una cuenta activa, te llegará un correo para crear una nueva contraseña. Si no te llega, pide una clave temporal en recepción.', codigo: 202);
    }
}
