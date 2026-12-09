<?php

namespace App\Http\Controllers\Api\Integraciones\Web;

use App\Http\Controllers\Controller;
use App\Services\Integraciones\MetaWhatsAppServicio;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Configuración de WhatsApp de Meta en Integraciones. Los secretos nunca se devuelven. */
class WhatsAppIntegracionControlador extends Controller
{
    public function __construct(private readonly MetaWhatsAppServicio $whatsapp) {}

    public function estado(): JsonResponse
    {
        return ApiResponse::exito('Estado de WhatsApp consultado.', $this->whatsapp->estado());
    }

    public function configurar(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'phone_number_id' => ['nullable', 'string', 'max:40', 'regex:/^\d+$/'],
            'waba_id' => ['nullable', 'string', 'max:40', 'regex:/^\d+$/'],
            'token' => ['nullable', 'string', 'max:1000'],
            'app_secret' => ['nullable', 'string', 'max:200'],
            'verify_token' => ['nullable', 'string', 'max:200'],
            'plantilla' => ['nullable', 'string', 'max:120', 'regex:/^[a-z0-9_]+$/'],
            'idioma' => ['nullable', 'string', 'max:10'],
            'version' => ['nullable', 'string', 'max:10', 'regex:/^v\d+\.\d+$/'],
            'activo' => ['nullable', 'boolean'],
        ], [
            'plantilla.regex' => 'El nombre de la plantilla solo admite minúsculas, números y guion bajo, como en Meta.',
            'phone_number_id.regex' => 'El identificador del número solo tiene dígitos.',
            'waba_id.regex' => 'El identificador de la cuenta solo tiene dígitos.',
        ]);

        return ApiResponse::exito('Configuración de WhatsApp guardada.', $this->whatsapp->configurar($datos, $request->user()?->id));
    }

    public function probar(): JsonResponse
    {
        return ApiResponse::exito('Conexión con WhatsApp verificada.', $this->whatsapp->probar());
    }
}
