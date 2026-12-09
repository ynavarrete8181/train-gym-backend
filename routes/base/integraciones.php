<?php

use App\Http\Controllers\Api\Integraciones\ConfiguracionIntegracionController;
use App\Http\Controllers\Api\Integraciones\GmailOAuthController;
use App\Http\Controllers\Api\Integraciones\Web\WhatsAppIntegracionControlador;
use App\Http\Controllers\Api\Integraciones\Webhooks\WhatsAppWebhookControlador;
use Illuminate\Support\Facades\Route;

Route::middleware(['base.auth', 'base.permiso:INTEGRACIONES-CONFIG'])->prefix('integraciones')->group(function (): void {
    Route::get('/', [ConfiguracionIntegracionController::class, 'index']);
    Route::get('/gmail/estado', [GmailOAuthController::class, 'estado']);
    Route::post('/gmail/configurar', [GmailOAuthController::class, 'configurar']);
    Route::post('/gmail/conectar', [GmailOAuthController::class, 'conectar']);
    Route::post('/gmail/desconectar', [GmailOAuthController::class, 'desconectar']);
    Route::get('/whatsapp/estado', [WhatsAppIntegracionControlador::class, 'estado']);
    Route::post('/whatsapp/configurar', [WhatsAppIntegracionControlador::class, 'configurar']);
    Route::post('/whatsapp/probar', [WhatsAppIntegracionControlador::class, 'probar']);
    Route::post('/proveedores', [ConfiguracionIntegracionController::class, 'proveedor']);
    Route::put('/proveedores/{id}', [ConfiguracionIntegracionController::class, 'proveedor']);
    Route::post('/servicios', [ConfiguracionIntegracionController::class, 'servicio']);
    Route::put('/servicios/{id}', [ConfiguracionIntegracionController::class, 'servicio']);
    Route::post('/credenciales', [ConfiguracionIntegracionController::class, 'credencial']);
    Route::get('/credenciales/{id}', [ConfiguracionIntegracionController::class, 'detalleCredencial']);
    Route::put('/credenciales/{id}', [ConfiguracionIntegracionController::class, 'credencial']);
    Route::post('/credenciales/{id}/probar', [ConfiguracionIntegracionController::class, 'probarCredencial']);
});

// Google vuelve aquí sin token de sesión; el state de un solo uso autentica este retorno.
Route::get('/integraciones/gmail/callback', [GmailOAuthController::class, 'callback']);

// Meta llama a este webhook sin sesión: se valida con el token de verificación y la firma HMAC.
Route::get('/integraciones/whatsapp/webhook', [WhatsAppWebhookControlador::class, 'verificar']);
Route::post('/integraciones/whatsapp/webhook', [WhatsAppWebhookControlador::class, 'recibir'])->middleware('throttle:120,1');
