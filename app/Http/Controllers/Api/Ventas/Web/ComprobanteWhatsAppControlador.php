<?php

namespace App\Http\Controllers\Api\Ventas\Web;

use App\Http\Controllers\Controller;
use App\Services\Ventas\ComprobanteWhatsAppServicio;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Envío del comprobante de una venta por WhatsApp desde la pantalla Comprobantes. */
class ComprobanteWhatsAppControlador extends Controller
{
    public function __construct(private readonly ComprobanteWhatsAppServicio $comprobantes) {}

    public function enviar(Request $request, int $id): JsonResponse
    {
        $datos = $request->validate(['telefono' => ['nullable', 'string', 'max:25']]);

        return ApiResponse::exito(
            'Comprobante enviado por WhatsApp.',
            $this->comprobantes->enviar($id, $datos['telefono'] ?? null, (int) $request->user()->id),
        );
    }

    public function historial(Request $request, int $id): JsonResponse
    {
        return ApiResponse::exito('Envíos por WhatsApp consultados.', $this->comprobantes->historial($id, (int) $request->user()->id));
    }
}
