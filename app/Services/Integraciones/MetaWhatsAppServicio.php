<?php

namespace App\Services\Integraciones;

use App\Services\Concerns\RegistraAuditoria;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * Comunicación con la API oficial de WhatsApp (Cloud API de Meta).
 *
 * Las credenciales viven cifradas en integraciones.credenciales (código META_WHATSAPP):
 * token del usuario del sistema, identificador del número, de la cuenta de WhatsApp,
 * secreto de la app (firma del webhook) y token de verificación del webhook.
 * La plantilla, el idioma y la versión de la API se guardan en el servicio
 * WHATSAPP_COMPROBANTE, que solo envía cuando está activo.
 */
class MetaWhatsAppServicio
{
    use RegistraAuditoria;

    public const CREDENCIAL = 'META_WHATSAPP';
    public const SERVICIO = 'WHATSAPP_COMPROBANTE';
    private const SECRETOS = ['token', 'app_secret', 'verify_token'];
    private const PUBLICOS = ['phone_number_id', 'waba_id'];

    public function estado(): array
    {
        $servicio = $this->servicio();
        $datos = $this->datos();
        $config = $this->configuracion($servicio);

        return [
            'activo' => (bool) ($servicio->activo ?? false),
            'configurado' => $this->configurado($datos),
            'phone_number_id' => $datos['phone_number_id'] ?? null,
            'waba_id' => $datos['waba_id'] ?? null,
            'secretos_guardados' => array_values(array_filter(self::SECRETOS, fn ($c) => filled($datos[$c] ?? null))),
            'plantilla' => $config['plantilla'] ?? 'comprobante_pago',
            'idioma' => $config['idioma'] ?? 'es',
            'version' => $config['version'] ?? 'v23.0',
            'ultima_prueba_estado' => $this->credencial()->ultima_prueba_estado ?? null,
            'ultima_prueba_mensaje' => $this->credencial()->ultima_prueba_mensaje ?? null,
            'ultima_prueba_at' => $this->credencial()->ultima_prueba_at ?? null,
            'webhook_url' => url('/api/base/integraciones/whatsapp/webhook'),
        ];
    }

    /** Guarda la configuración. Los secretos vacíos conservan el valor anterior. */
    public function configurar(array $entrada, ?int $usuarioId): array
    {
        $credencial = $this->credencial();
        $datos = $this->datos();
        foreach ([...self::PUBLICOS, ...self::SECRETOS] as $campo) {
            $valor = trim((string) ($entrada[$campo] ?? ''));
            if ($valor !== '') {
                $datos[$campo] = $valor;
            }
        }
        DB::table('integraciones.credenciales')->where('id', $credencial->id)->update([
            'datos_cifrados' => Crypt::encryptString(json_encode($datos, JSON_THROW_ON_ERROR)),
            'updated_by' => $usuarioId, 'updated_at' => now(),
        ]);

        $servicio = $this->servicio();
        $config = array_merge($this->configuracion($servicio), array_filter([
            'plantilla' => trim((string) ($entrada['plantilla'] ?? '')),
            'idioma' => trim((string) ($entrada['idioma'] ?? '')),
            'version' => trim((string) ($entrada['version'] ?? '')),
        ]));
        $activo = (bool) ($entrada['activo'] ?? $servicio->activo);
        if ($activo && ! $this->configurado($datos)) {
            throw ValidationException::withMessages(['activo' => 'Para activar el envío completa el token y el identificador del número.']);
        }
        DB::table('integraciones.servicios')->where('id', $servicio->id)->update([
            'configuracion' => json_encode($config), 'activo' => $activo, 'updated_at' => now(),
        ]);

        // Solo metadatos: los valores secretos nunca se auditan.
        $this->auditar('integraciones', 'ACTUALIZAR', 'integraciones.credenciales', $credencial->id, null, (object) [
            'codigo' => self::CREDENCIAL, 'activo' => $activo, 'plantilla' => $config['plantilla'] ?? null,
            'campos_configurados' => array_keys(array_filter($datos, fn ($v) => filled($v))),
        ], 'Configuración de WhatsApp (secretos no auditados).');

        return $this->estado();
    }

    /** Consulta el número en Meta para comprobar token e identificador, sin enviar mensajes. */
    public function probar(): array
    {
        $datos = $this->datos();
        if (! $this->configurado($datos)) {
            throw ValidationException::withMessages(['whatsapp' => 'Completa el token y el identificador del número antes de probar.']);
        }
        $respuesta = $this->http($datos)->get($this->url($datos['phone_number_id']), [
            'fields' => 'display_phone_number,verified_name,quality_rating',
        ]);
        $ok = $respuesta->successful() && $respuesta->json('display_phone_number');
        $mensaje = $ok
            ? sprintf('Conectado: %s (%s).', $respuesta->json('verified_name') ?: 'sin nombre verificado', $respuesta->json('display_phone_number'))
            : $this->mensajeError($respuesta);

        DB::table('integraciones.credenciales')->where('codigo', self::CREDENCIAL)->update([
            'ultima_prueba_estado' => $ok ? 'EXITOSA' : 'ERROR', 'ultima_prueba_mensaje' => mb_substr($mensaje, 0, 500),
            'ultima_prueba_at' => now(), 'updated_at' => now(),
        ]);
        if (! $ok) {
            throw ValidationException::withMessages(['whatsapp' => $mensaje]);
        }

        return [
            'numero' => $respuesta->json('display_phone_number'),
            'nombre' => $respuesta->json('verified_name'),
            'calidad' => $respuesta->json('quality_rating'),
            'mensaje' => $mensaje,
        ];
    }

    /**
     * Envía la plantilla aprobada con el PDF como documento de encabezado.
     *
     * @param  array<int, string>  $parametros  valores de {{1}}, {{2}}, … del cuerpo
     * @return array{mensaje_id: string}
     */
    public function enviarDocumento(string $telefono, string $pdf, string $nombreArchivo, array $parametros): array
    {
        $this->asegurarDisponible();
        $servicio = $this->servicio();
        $datos = $this->datos();
        $config = $this->configuracion($servicio);

        // 1. Se sube el PDF a Meta y se obtiene su identificador.
        $subida = $this->http($datos)
            ->attach('file', $pdf, $nombreArchivo, ['Content-Type' => 'application/pdf'])
            ->post($this->url($datos['phone_number_id'].'/media', $config), ['messaging_product' => 'whatsapp', 'type' => 'application/pdf']);
        if (! $subida->successful() || ! $subida->json('id')) {
            throw ValidationException::withMessages(['whatsapp' => 'No se pudo subir el comprobante a WhatsApp. '.$this->mensajeError($subida)]);
        }

        // 2. Se envía la plantilla con el documento y los datos del cuerpo.
        $envio = $this->http($datos)->post($this->url($datos['phone_number_id'].'/messages', $config), [
            'messaging_product' => 'whatsapp',
            'to' => $telefono,
            'type' => 'template',
            'template' => [
                'name' => $config['plantilla'] ?? 'comprobante_pago',
                'language' => ['code' => $config['idioma'] ?? 'es'],
                'components' => [
                    ['type' => 'header', 'parameters' => [['type' => 'document', 'document' => ['id' => $subida->json('id'), 'filename' => $nombreArchivo]]]],
                    ['type' => 'body', 'parameters' => array_map(fn ($v) => ['type' => 'text', 'text' => (string) $v], array_values($parametros))],
                ],
            ],
        ]);
        $mensajeId = (string) $envio->json('messages.0.id');
        if (! $envio->successful() || $mensajeId === '') {
            throw ValidationException::withMessages(['whatsapp' => $this->mensajeError($envio)]);
        }

        return ['mensaje_id' => $mensajeId];
    }

    /** Falla con un mensaje claro si el envío está desactivado o sin credenciales. */
    public function asegurarDisponible(): void
    {
        if (! $this->servicio()->activo) {
            throw ValidationException::withMessages(['whatsapp' => 'El envío por WhatsApp está desactivado. Actívalo en Integraciones.']);
        }
        if (! $this->configurado($this->datos())) {
            throw ValidationException::withMessages(['whatsapp' => 'WhatsApp no está configurado. Completa los datos en Integraciones.']);
        }
    }

    /** Verificación inicial del webhook: Meta envía el token configurado y espera el desafío. */
    public function verificarSuscripcion(?string $modo, ?string $token, ?string $desafio): ?string
    {
        $esperado = (string) ($this->datos()['verify_token'] ?? '');

        return $modo === 'subscribe' && $esperado !== '' && hash_equals($esperado, (string) $token) ? (string) $desafio : null;
    }

    /** Comprueba la firma X-Hub-Signature-256 con el secreto de la app. */
    public function firmaValida(string $cuerpo, ?string $firma): bool
    {
        $secreto = (string) ($this->datos()['app_secret'] ?? '');
        if ($secreto === '' || ! $firma) {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $cuerpo, $secreto), $firma);
    }

    /**
     * Convierte un número de Ecuador a formato internacional sin «+» (593…).
     * Devuelve null si no parece un celular válido.
     */
    public static function normalizarTelefono(?string $telefono): ?string
    {
        $digitos = preg_replace('/\D+/', '', (string) $telefono);
        if (str_starts_with($digitos, '00')) {
            $digitos = substr($digitos, 2);
        }
        if (preg_match('/^09\d{8}$/', $digitos)) {
            return '593'.substr($digitos, 1);
        }
        if (preg_match('/^9\d{8}$/', $digitos)) {
            return '593'.$digitos;
        }
        if (preg_match('/^5939\d{8}$/', $digitos)) {
            return $digitos;
        }
        // Otros países: se acepta un número internacional completo (8 a 15 dígitos, sin 0 inicial).
        return preg_match('/^[1-9]\d{9,14}$/', $digitos) && ! str_starts_with($digitos, '593') ? $digitos : null;
    }

    private function http(array $datos)
    {
        return Http::withToken((string) $datos['token'])->acceptJson()->timeout(30)->connectTimeout(10);
    }

    private function url(string $ruta, ?array $config = null): string
    {
        $config ??= $this->configuracion($this->servicio());

        return 'https://graph.facebook.com/'.($config['version'] ?? 'v23.0').'/'.ltrim($ruta, '/');
    }

    private function mensajeError(Response $respuesta): string
    {
        $codigo = (int) $respuesta->json('error.code');
        $detalle = (string) ($respuesta->json('error.error_data.details') ?: $respuesta->json('error.message'));

        return match (true) {
            $codigo === 190 => 'El token de WhatsApp no es válido o venció. Genera uno nuevo con el usuario del sistema.',
            $codigo === 132001 => 'La plantilla no existe o no está aprobada en ese idioma. Revisa el nombre y el idioma en Integraciones.',
            $codigo === 132000 => 'La plantilla no coincide con los datos enviados (cantidad de variables).',
            $codigo === 131026 => 'El número no tiene WhatsApp o no puede recibir el mensaje.',
            $codigo === 131030 => 'Con el número de prueba de Meta solo se puede enviar a los números autorizados en la app.',
            in_array($codigo, [131047, 131051], true) => 'WhatsApp rechazó el mensaje: '.$detalle,
            $codigo === 100 => 'Meta rechazó la solicitud: revisa el identificador del número. '.$detalle,
            default => $detalle !== '' ? 'WhatsApp respondió: '.$detalle : 'WhatsApp no respondió correctamente (HTTP '.$respuesta->status().').',
        };
    }

    private function configurado(array $datos): bool
    {
        return filled($datos['token'] ?? null) && filled($datos['phone_number_id'] ?? null);
    }

    private function credencial(): object
    {
        $credencial = DB::table('integraciones.credenciales')->where('codigo', self::CREDENCIAL)->first();
        if (! $credencial) {
            throw ValidationException::withMessages(['whatsapp' => 'Falta el perfil de WhatsApp. Ejecuta las migraciones.']);
        }

        return $credencial;
    }

    private function servicio(): object
    {
        $servicio = DB::table('integraciones.servicios')->where('codigo', self::SERVICIO)->first();
        if (! $servicio) {
            throw ValidationException::withMessages(['whatsapp' => 'Falta el servicio de WhatsApp. Ejecuta las migraciones.']);
        }

        return $servicio;
    }

    private function datos(): array
    {
        $cifrado = $this->credencial()->datos_cifrados;
        if (! $cifrado) {
            return [];
        }
        try {
            return json_decode(Crypt::decryptString($cifrado), true, 512, JSON_THROW_ON_ERROR) ?: [];
        } catch (\Throwable) {
            throw ValidationException::withMessages(['whatsapp' => 'No se pudo leer la configuración cifrada de WhatsApp.']);
        }
    }

    private function configuracion(object $servicio): array
    {
        return is_string($servicio->configuracion) ? (json_decode($servicio->configuracion, true) ?: []) : (array) $servicio->configuracion;
    }
}
