<?php

namespace App\Services\Ventas;

use App\Services\Integraciones\MetaWhatsAppServicio;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Envía el comprobante de una venta pagada por WhatsApp, con la plantilla aprobada
 * en Meta y el PDF adjunto. Cada envío queda en ventas.comprobante_envios (canal
 * WHATSAPP) y su estado se actualiza con lo que informa el webhook de Meta.
 *
 * Plantilla esperada (categoría Utilidad): encabezado de tipo documento y cuerpo con
 * {{1}} nombre del cliente, {{2}} total pagado y {{3}} número de comprobante.
 */
class ComprobanteWhatsAppServicio
{
    /** Estados de Meta en orden: un estado anterior nunca reemplaza a uno posterior. */
    private const ORDEN = ['PROCESANDO' => 0, 'ENVIADO' => 1, 'ENTREGADO' => 2, 'LEIDO' => 3];

    public function __construct(
        private readonly VentaServicio $ventas,
        private readonly ComprobantePdfServicio $pdfs,
        private readonly MetaWhatsAppServicio $whatsapp,
    ) {
    }

    public function enviar(int $comprobanteId, ?string $telefono, ?int $usuarioId = null): array
    {
        $venta = $this->ventas->detalleVenta($this->ventas->ventaDelComprobante($comprobanteId), $usuarioId);
        if (strtoupper((string) ($venta->estado ?? '')) !== 'PAGADA') {
            throw ValidationException::withMessages(['venta_id' => 'El comprobante solo se envía cuando la venta está pagada.']);
        }
        if (! $venta->comprobante || strtoupper((string) $venta->comprobante->estado) !== 'EMITIDO') {
            throw ValidationException::withMessages(['comprobante' => 'El comprobante todavía no está emitido.']);
        }

        $this->whatsapp->asegurarDisponible();
        $destino = MetaWhatsAppServicio::normalizarTelefono($telefono ?: ($venta->cliente_telefono ?? null));
        if (! $destino) {
            throw ValidationException::withMessages(['telefono' => 'Ingresa un celular válido, por ejemplo 0991234567.']);
        }

        $pagado = collect($venta->pagos ?? [])->where('estado', 'CONFIRMADO')->sum(fn ($p) => (float) $p->monto);
        $numero = (string) ($venta->comprobante->numero ?? $venta->numero);
        $nombreArchivo = preg_replace('/[^A-Za-z0-9._-]/', '_', $numero).'.pdf';

        $envioId = DB::table('ventas.comprobante_envios')->insertGetId([
            'comprobante_id' => $venta->comprobante->id, 'venta_id' => $venta->id,
            'canal' => 'WHATSAPP', 'telefono_destino' => $destino,
            'tipo' => DB::table('ventas.comprobante_envios')->where('comprobante_id', $venta->comprobante->id)->where('canal', 'WHATSAPP')->exists() ? 'REENVIO' : 'ENVIO',
            'estado' => 'PROCESANDO', 'solicitado_por' => $usuarioId,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        try {
            $resultado = $this->whatsapp->enviarDocumento($destino, $this->pdfs->generar($venta), $nombreArchivo, [
                $this->primerNombre((string) ($venta->cliente_nombre ?? 'cliente')),
                '$'.number_format((float) $pagado, 2, '.', ','),
                $numero,
            ]);
        } catch (Throwable $e) {
            $mensaje = $e instanceof ValidationException ? collect($e->errors())->flatten()->first() : 'No se pudo enviar el comprobante por WhatsApp.';
            DB::table('ventas.comprobante_envios')->where('id', $envioId)->update([
                'estado' => 'ERROR', 'mensaje_error' => mb_substr((string) $mensaje, 0, 1000), 'updated_at' => now(),
            ]);
            if ($e instanceof ValidationException) {
                throw $e;
            }
            report($e);
            throw ValidationException::withMessages(['whatsapp' => $mensaje]);
        }

        DB::table('ventas.comprobante_envios')->where('id', $envioId)->update([
            'estado' => 'ENVIADO', 'mensaje_id' => $resultado['mensaje_id'], 'enviado_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('ventas.comprobantes')->where('id', $venta->comprobante->id)->update([
            'ultimo_envio_at' => now(), 'cantidad_envios' => DB::raw('COALESCE(cantidad_envios, 0) + 1'), 'updated_at' => now(),
        ]);

        return ['ok' => true, 'telefono_destino' => '+'.$destino, 'estado' => 'ENVIADO'];
    }

    /** Historial de envíos por WhatsApp de un comprobante, del más reciente al más antiguo. */
    public function historial(int $comprobanteId, ?int $usuarioId = null): array
    {
        $venta = $this->ventas->detalleVenta($this->ventas->ventaDelComprobante($comprobanteId), $usuarioId);

        return DB::table('ventas.comprobante_envios as ce')
            ->leftJoin('seguridad.users as u', 'u.id', '=', 'ce.solicitado_por')
            ->where('ce.venta_id', $venta->id)->where('ce.canal', 'WHATSAPP')
            ->orderByDesc('ce.id')
            ->get(['ce.id', 'ce.tipo', 'ce.estado', 'ce.telefono_destino', 'ce.mensaje_error', 'ce.created_at',
                'ce.enviado_at', 'ce.entregado_at', 'ce.leido_at', 'u.name as solicitado_por_nombre'])
            ->all();
    }

    /**
     * Aplica los estados que Meta envía al webhook (sent, delivered, read, failed).
     * Devuelve cuántos envíos se actualizaron.
     */
    public function aplicarEstados(array $payload): int
    {
        $actualizados = 0;
        foreach ((array) ($payload['entry'] ?? []) as $entrada) {
            foreach ((array) ($entrada['changes'] ?? []) as $cambio) {
                foreach ((array) data_get($cambio, 'value.statuses', []) as $estado) {
                    $actualizados += $this->aplicarEstado($estado) ? 1 : 0;
                }
            }
        }

        return $actualizados;
    }

    private function aplicarEstado(array $estado): bool
    {
        $mensajeId = (string) ($estado['id'] ?? '');
        $nuevo = match ($estado['status'] ?? null) {
            'sent' => 'ENVIADO', 'delivered' => 'ENTREGADO', 'read' => 'LEIDO', 'failed' => 'ERROR', default => null,
        };
        if ($mensajeId === '' || ! $nuevo) {
            return false;
        }
        $envio = DB::table('ventas.comprobante_envios')->where('canal', 'WHATSAPP')->where('mensaje_id', $mensajeId)->first();
        if (! $envio) {
            return false;
        }
        $cuando = isset($estado['timestamp']) ? now()->setTimestamp((int) $estado['timestamp']) : now();

        $cambios = ['updated_at' => now()];
        if ($nuevo === 'ERROR') {
            $cambios['estado'] = 'ERROR';
            $cambios['mensaje_error'] = mb_substr((string) (data_get($estado, 'errors.0.error_data.details') ?: data_get($estado, 'errors.0.title') ?: 'WhatsApp no pudo entregar el mensaje.'), 0, 1000);
        } elseif ($envio->estado === 'ERROR' || (self::ORDEN[$nuevo] ?? 0) >= (self::ORDEN[$envio->estado] ?? 0)) {
            $cambios['estado'] = $nuevo;
        }
        if ($nuevo === 'ENTREGADO' && ! $envio->entregado_at) {
            $cambios['entregado_at'] = $cuando;
        }
        if ($nuevo === 'LEIDO') {
            $cambios['leido_at'] = $envio->leido_at ?? $cuando;
            $cambios['entregado_at'] = $envio->entregado_at ?? $cuando;
        }
        DB::table('ventas.comprobante_envios')->where('id', $envio->id)->update($cambios);

        return true;
    }

    private function primerNombre(string $nombre): string
    {
        $partes = preg_split('/\s+/', trim($nombre)) ?: [];

        return mb_convert_case(mb_strtolower($partes[0] ?? 'cliente'), MB_CASE_TITLE);
    }
}
