<?php

use App\Http\Controllers\Api\Clientes\Web\DeportistaControlador;
use App\Http\Controllers\Api\Equipo\Web\EntrenadorControlador;
use App\Http\Controllers\Api\Equipo\Web\HorarioEntrenadorControlador;
use App\Http\Controllers\Api\Membresias\Web\MembresiaControlador;
use App\Http\Controllers\Api\Membresias\Web\PlanControlador;
use App\Http\Controllers\Api\Agenda\Web\CatalogoServicioControlador;
use App\Http\Controllers\Api\Agenda\Web\HorarioControlador;
use App\Http\Controllers\Api\Agenda\Web\ReservaControlador;
use Illuminate\Support\Facades\Route;

Route::middleware(['base.auth'])->group(function (): void {
    Route::middleware(['base.permiso:GIMNASIO-PLANES'])->group(function (): void {
        Route::get('planes', [PlanControlador::class, 'index'])->name('dominio.planes.index');
        Route::post('planes', [PlanControlador::class, 'store'])->name('dominio.planes.store');
        Route::get('planes/{id}', [PlanControlador::class, 'show'])->whereNumber('id')->name('dominio.planes.show');
        Route::put('planes/{id}', [PlanControlador::class, 'update'])->whereNumber('id')->name('dominio.planes.update');
        Route::delete('planes/{id}', [PlanControlador::class, 'destroy'])->whereNumber('id')->name('dominio.planes.destroy');
    });

    Route::middleware(['base.permiso:GIMNASIO-DEPORTISTAS'])->group(function (): void {
        Route::get('clientes', [DeportistaControlador::class, 'index'])->name('dominio.clientes.index');
        Route::post('clientes', [DeportistaControlador::class, 'store'])->name('dominio.clientes.store');
        Route::get('clientes/{id}', [DeportistaControlador::class, 'show'])->whereNumber('id')->name('dominio.clientes.show');
        Route::put('clientes/{id}', [DeportistaControlador::class, 'update'])->whereNumber('id')->name('dominio.clientes.update');
        Route::get('deportistas', [DeportistaControlador::class, 'index'])->name('dominio.deportistas.index');
        Route::post('deportistas', [DeportistaControlador::class, 'store'])->name('dominio.deportistas.store');
        Route::get('deportistas/{id}', [DeportistaControlador::class, 'show'])->whereNumber('id')->name('dominio.deportistas.show');
        Route::put('deportistas/{id}', [DeportistaControlador::class, 'update'])->whereNumber('id')->name('dominio.deportistas.update');
    });

    Route::middleware(['base.permiso:GIMNASIO-MEMBRESIAS'])->group(function (): void {
        Route::get('membresias', [MembresiaControlador::class, 'index'])->name('dominio.membresias.index');
        Route::post('membresias', [MembresiaControlador::class, 'store'])->name('dominio.membresias.store');
        Route::get('membresias/{id}', [MembresiaControlador::class, 'show'])->name('dominio.membresias.show');
        Route::put('membresias/{id}', [MembresiaControlador::class, 'update'])->name('dominio.membresias.update');
    });

    Route::middleware(['base.permiso:GIMNASIO-ENTRENADORES'])->group(function (): void {
        Route::get('entrenadores', [EntrenadorControlador::class, 'index'])->name('dominio.entrenadores.index');
        Route::post('entrenadores', [EntrenadorControlador::class, 'store'])->name('dominio.entrenadores.store');
        Route::put('entrenadores/{id}', [EntrenadorControlador::class, 'update'])->name('dominio.entrenadores.update');
        Route::get('entrenadores/horarios/catalogos', [HorarioEntrenadorControlador::class, 'catalogos'])->name('dominio.entrenadores.horarios.catalogos');
        Route::get('entrenadores/{entrenadorId}/horarios', [HorarioEntrenadorControlador::class, 'index'])->name('dominio.entrenadores.horarios.index');
        Route::post('entrenadores/{entrenadorId}/horarios', [HorarioEntrenadorControlador::class, 'store'])->name('dominio.entrenadores.horarios.store');
        Route::put('entrenadores/{entrenadorId}/horarios/{id}', [HorarioEntrenadorControlador::class, 'update'])->name('dominio.entrenadores.horarios.update');
    });

    Route::middleware(['base.permiso:GIMNASIO-CATEGORIAS-SERVICIO'])->group(function (): void {
        Route::get('categorias-servicio', [CatalogoServicioControlador::class, 'categorias'])->name('dominio.categorias-servicio.index');
        Route::post('categorias-servicio', [CatalogoServicioControlador::class, 'guardarCategoria'])->name('dominio.categorias-servicio.store');
        Route::put('categorias-servicio/{id}', [CatalogoServicioControlador::class, 'guardarCategoria'])->name('dominio.categorias-servicio.update');
    });

    Route::middleware(['base.permiso:GIMNASIO-SERVICIOS'])->group(function (): void {
        Route::get('servicios', [CatalogoServicioControlador::class, 'servicios'])->name('dominio.servicios.index');
        Route::post('servicios', [CatalogoServicioControlador::class, 'guardarServicio'])->name('dominio.servicios.store');
        Route::put('servicios/{id}', [CatalogoServicioControlador::class, 'guardarServicio'])->name('dominio.servicios.update');
    });

    Route::middleware(['base.permiso:GIMNASIO-HORARIOS,GIMNASIO-HORARIOS-CLASES'])->group(function (): void {
        Route::get('horarios', [HorarioControlador::class, 'horarios'])->name('dominio.horarios.index');
        Route::get('horarios-entrenadores-disponibles', [HorarioControlador::class, 'entrenadoresDisponibles'])->name('dominio.horarios.entrenadores-disponibles');
        Route::get('horarios/{id}/detalle', [HorarioControlador::class, 'detalleHorario'])->name('dominio.horarios.detalle');
        Route::post('horarios', [HorarioControlador::class, 'guardarHorario'])->name('dominio.horarios.store');
        Route::put('horarios/{id}', [HorarioControlador::class, 'guardarHorario'])->name('dominio.horarios.update');
        Route::patch('horarios/{id}/desactivar', [HorarioControlador::class, 'desactivarHorario'])->name('dominio.horarios.desactivar');
        Route::delete('horarios/{id}', [HorarioControlador::class, 'eliminarHorario'])->name('dominio.horarios.destroy');
    });

    Route::middleware(['base.permiso:GIMNASIO-RESERVAS-DIA'])->group(function (): void {
        Route::get('reservas-dia', [ReservaControlador::class, 'reservasDia'])->name('dominio.reservas-dia.index');
        Route::post('reservas-dia', [ReservaControlador::class, 'guardarReservaDia'])->name('dominio.reservas-dia.store');
        Route::put('reservas-dia/{id}', [ReservaControlador::class, 'guardarReservaDia'])->name('dominio.reservas-dia.update');
        Route::get('reservas-dia-resumen-semana', [ReservaControlador::class, 'resumenSemana'])->name('dominio.reservas-dia.resumen-semana');
        Route::get('reservas-dia-turnos', [ReservaControlador::class, 'turnosDelDia'])->name('dominio.reservas-dia.turnos');
        Route::post('reservas-dia/{id}/llegada', [ReservaControlador::class, 'marcarLlegada'])->name('dominio.reservas-dia.llegada');
    });
});
