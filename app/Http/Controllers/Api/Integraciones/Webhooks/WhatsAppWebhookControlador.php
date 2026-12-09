<?php

namespace App\Http\Controllers\Api\Integraciones\Webhooks;

use App\Http\Controllers\Controller;
use App\Services\Integraciones\MetaWhatsAppServicio;
use App\Services\Ventas\ComprobanteWhatsAppServicio;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Webhook público de Meta. No usa sesión: la suscripción se valida con el token de
 * verificación y cada aviso con la firma HMAC del secreto de la app.
 */
class WhatsAppWebhookControlador extends Controller
{
    public function __construct(
        private readonly MetaWhatsAppServicio $whatsapp,
        private readonly ComprobanteWhatsAppServicio $comprobantes,
    ) {}

    public function verificar(Request $request)
    {
        $desafio = $this->whatsapp->verificarSuscripcion(
            $request->query('hub_mode'), $request->query('hub_verify_token'), $request->query('hub_challenge'),
        );

        return $desafio !== null
            ? response($desafio, 200)->header('Content-Type', 'text/plain')
            : response('Token de verificación no válido.', 403);
    }

    public function recibir(Request $request)
    {
        if (! $this->whatsapp->firmaValida($request->getContent(), $request->header('X-Hub-Signature-256'))) {
            Log::warning('Webhook de WhatsApp con firma no válida.');

            return response('Firma no válida.', 401);
        }
        $this->comprobantes->aplicarEstados($request->json()->all());

        // Meta reintenta si no recibe 200; los avisos que no son de comprobantes se ignoran.
        return response('OK', 200);
    }
}
