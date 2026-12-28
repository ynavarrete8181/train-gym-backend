<?php

use App\Http\Controllers\Api\Ventas\Web\CarteraControlador;
use App\Http\Controllers\Api\Ventas\Web\ComprobanteWhatsAppControlador;
use App\Http\Controllers\Api\Ventas\Web\TurnoCajaControlador;
use App\Http\Controllers\Api\Ventas\Web\VentaControlador;
use Illuminate\Support\Facades\Route;

Route::middleware(['base.auth'])->prefix('ventas')->group(function (): void {
    Route::middleware(['base.permiso:VENTAS-CAJAS'])->group(function (): void {
        Route::get('cajas', [VentaControlador::class, 'cajas'])->name('ventas.cajas.index');
        Route::post('cajas', [VentaControlador::class, 'guardarCaja'])->name('ventas.cajas.store');
        Route::put('cajas/{id}', [VentaControlador::class, 'guardarCaja'])->name('ventas.cajas.update');
    });

    Route::middleware(['base.permiso:VENTAS-TURNOS-CAJA'])->group(function (): void {
        Route::get('turnos-caja', [TurnoCajaControlador::class, 'index'])->name('ventas.turnos-caja.index');
        Route::get('turnos-caja/actual', [TurnoCajaControlador::class, 'actual'])->name('ventas.turnos-caja.actual');
        Route::post('turnos-caja/abrir', [TurnoCajaControlador::class, 'abrir'])->name('ventas.turnos-caja.abrir');
        Route::post('turnos-caja/{id}/cerrar', [TurnoCajaControlador::class, 'cerrar'])->name('ventas.turnos-caja.cerrar');
        Route::post('turnos-caja/{id}/conciliar', [TurnoCajaControlador::class, 'conciliar'])->name('ventas.turnos-caja.conciliar');
    });

    Route::middleware(['base.permiso:VENTAS-VENTAS'])->group(function (): void {
        Route::get('ventas', [VentaControlador::class, 'ventas'])->name('ventas.ventas.index');
        Route::get('ventas/{id}/detalle', [VentaControlador::class, 'detalleVenta'])->name('ventas.ventas.detalle');
        Route::get('ventas/{id}/comprobante.pdf', [VentaControlador::class, 'comprobantePdf'])->name('ventas.ventas.comprobante-pdf');
        Route::get('pos/cuentas-abiertas', [VentaControlador::class, 'cuentasAbiertasPos'])->name('ventas.pos.cuentas-abiertas');
        Route::get('pos/renovaciones-por-adelantar', [VentaControlador::class, 'renovacionesPorAdelantarPos'])->name('ventas.pos.renovaciones-por-adelantar');
        Route::get('pos/contexto', [VentaControlador::class, 'contextoPos'])->name('ventas.pos.contexto');
        Route::get('pos/cotizar-beneficio', [VentaControlador::class, 'cotizarBeneficioPos'])->name('ventas.pos.cotizar-beneficio');
        Route::post('pos', [VentaControlador::class, 'guardarVentaPos'])->name('ventas.pos.store');
        Route::put('pos/{id}', [VentaControlador::class, 'actualizarVentaPos'])->name('ventas.pos.update');
        Route::post('pos/cobrar', [VentaControlador::class, 'cobrarVentaPos'])->name('ventas.pos.cobrar');
        Route::post('pos/cobrar-grupo', [VentaControlador::class, 'cobrarGrupoPos'])->name('ventas.pos.cobrar-grupo');
        Route::get('pos/cobros/{codigo}/comprobante.pdf', [VentaControlador::class, 'comprobanteCobroPdf'])->name('ventas.pos.cobro-comprobante-pdf');
        Route::post('pos/{id}/cobrar', [VentaControlador::class, 'cobrarVentaPosExistente'])->name('ventas.pos.cobrar-existente');
        Route::post('pos/{id}/anular', [VentaControlador::class, 'anularVentaPos'])->whereNumber('id')->name('ventas.pos.anular');
        Route::post('ventas', [VentaControlador::class, 'guardarVenta'])->name('ventas.ventas.store');
        Route::put('ventas/{id}', [VentaControlador::class, 'guardarVenta'])->name('ventas.ventas.update');
    });

    Route::middleware(['base.permiso:VENTAS-PAGOS'])->group(function (): void {
        Route::get('pagos', [VentaControlador::class, 'pagos'])->name('ventas.pagos.index');
        Route::post('pagos', [VentaControlador::class, 'guardarPago'])->name('ventas.pagos.store');
        Route::put('pagos/{id}/metodo', [VentaControlador::class, 'corregirMetodoPago'])->whereNumber('id')->name('ventas.pagos.corregir-metodo');
        Route::put('pagos/cobros/{operacion}/banco', [VentaControlador::class, 'completarBancoCobro'])->where('operacion', '[A-Za-z0-9\-]+')->name('ventas.pagos.completar-banco');
    });

    Route::middleware(['base.permiso:VENTAS-COMPROBANTES'])->group(function (): void {
        Route::get('comprobantes', [VentaControlador::class, 'comprobantes'])->name('ventas.comprobantes.index');
        Route::post('ventas/{id}/anular-pagada', [VentaControlador::class, 'anularVentaPagada'])->whereNumber('id')->name('ventas.ventas.anular-pagada');
        Route::post('comprobantes/{id}/reenviar', [VentaControlador::class, 'reenviarComprobante'])->name('ventas.comprobantes.reenviar');
        Route::post('comprobantes/{id}/whatsapp', [ComprobanteWhatsAppControlador::class, 'enviar'])->whereNumber('id')->name('ventas.comprobantes.whatsapp');
        Route::get('comprobantes/{id}/whatsapp', [ComprobanteWhatsAppControlador::class, 'historial'])->whereNumber('id')->name('ventas.comprobantes.whatsapp.historial');
    });

    require __DIR__.'/ventas/reportes.php';

    Route::middleware(['base.permiso:VENTAS-CARTERA'])->group(function (): void {
        Route::get('cartera', [CarteraControlador::class, 'index'])->name('ventas.cartera.index');
        Route::get('cartera/{id}', [CarteraControlador::class, 'detalle'])->name('ventas.cartera.detalle');
        Route::put('cartera/{id}', [CarteraControlador::class, 'actualizar'])->name('ventas.cartera.update');
        Route::post('cartera/{id}/gestiones', [CarteraControlador::class, 'registrarGestion'])->name('ventas.cartera.gestiones.store');
        Route::post('cartera/{id}/compromisos', [CarteraControlador::class, 'registrarCompromiso'])->name('ventas.cartera.compromisos.store');
        Route::patch('cartera/compromisos/{id}', [CarteraControlador::class, 'actualizarCompromiso'])->name('ventas.cartera.compromisos.update');
    });
});
