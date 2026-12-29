<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Services\Seguridad\AuthService;
use App\Services\Seguridad\MenuService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LoginController extends Controller
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly MenuService $menuService,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        // Compatibilidad: integraciones web pueden seguir enviando "email".
        $identificador = $request->input('identificador', $request->input('email'));
        $datos = validator([
            'identificador' => $identificador,
            'password' => $request->input('password'),
        ], [
            'identificador' => ['required', 'string', 'max:160', 'regex:'.AuthService::PATRON_IDENTIFICADOR],
            'password' => ['required', 'string'],
        ])->validate();

        $login = $this->authService->intentarLogin($datos['identificador'], $datos['password']);

        if (! $login) {
            return ApiResponse::error('Credenciales incorrectas o usuario inactivo.', codigo: 401);
        }

        return ApiResponse::exito('Inicio de sesión correcto.', [
            'token' => $login['token'],
            'usuario' => [
                'id' => $login['usuario']->id,
                'name' => $login['usuario']->name,
                'email' => $login['usuario']->email,
                'cedula' => $login['usuario']->cedula,
                'usr_tipo' => $login['usuario']->usr_tipo,
                'requiere_cambio_password' => (bool) $login['usuario']->requiere_cambio_password,
                'rol_nombre' => \Illuminate\Support\Facades\DB::table('seguridad.cpu_userrole')
                    ->where('id_userrole', $login['usuario']->usr_tipo)->value('role'),
            ],
            'menuItems' => $this->menuService->obtenerMenuUsuario($login['usuario']),
        ]);
    }
}
