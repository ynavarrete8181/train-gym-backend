<?php

use App\Http\Controllers\Api\Entrenamiento\Web\EntrenamientoControlador;
use App\Http\Controllers\Api\Entrenamiento\Web\PlanificacionControlador;
use App\Http\Controllers\Api\Entrenamiento\Web\PizarraPublicadaControlador;
use App\Http\Controllers\Api\Entrenamiento\Web\PruebaRmControlador;
use App\Http\Controllers\Api\Entrenamiento\Web\PruebasRendimientoControlador;
use Illuminate\Support\Facades\Route;

Route::middleware(['base.auth'])->prefix('entrenamiento')->group(function (): void {
    // Planificación: todos los deportistas y quién ejecuta el plan de cada uno.
    Route::middleware(['base.permiso:ENTRENAMIENTO-PLANIFICACION'])->group(function (): void {
        Route::get('planificacion/deportistas', [PlanificacionControlador::class, 'deportistas'])->name('entrenamiento.planificacion.deportistas');
        Route::put('planificacion/deportistas/{id}/entrenador', [PlanificacionControlador::class, 'asignarEntrenador'])->whereNumber('id')->name('entrenamiento.planificacion.entrenador');
        Route::post('planificacion/deportistas/{id}/pretemporada', [PlanificacionControlador::class, 'crearPretemporada'])->whereNumber('id')->name('entrenamiento.planificacion.pretemporada');
        // Quien planifica decide qué rutinas modelo están en la pizarra de cada sede.
        Route::put('pizarra-publicada', [PizarraPublicadaControlador::class, 'publicar'])->name('entrenamiento.pizarra-publicada.update');
    });

    Route::get('sesiones', [EntrenamientoControlador::class, 'sesiones'])
        ->middleware('base.permiso:ENTRENAMIENTO-SESIONES')
        ->name('entrenamiento.sesiones.index');
    Route::get('pizarra', [EntrenamientoControlador::class, 'pizarra'])
        ->middleware('base.permiso:ENTRENAMIENTO-SESIONES')
        ->name('entrenamiento.pizarra');
    Route::get('pizarra-publicada', [PizarraPublicadaControlador::class, 'mostrar'])
        ->middleware('base.permiso:ENTRENAMIENTO-SESIONES')
        ->name('entrenamiento.pizarra-publicada');
    Route::get('pizarra-general', [EntrenamientoControlador::class, 'pizarraGeneral'])
        ->middleware('base.permiso:ENTRENAMIENTO-SESIONES')
        ->name('entrenamiento.pizarra-general');
    Route::post('pizarra-general', [EntrenamientoControlador::class, 'guardarPizarraGeneral'])
        ->middleware('base.permiso:ENTRENAMIENTO-SESIONES')
        ->name('entrenamiento.pizarra-general.store');
    Route::post('pizarra-general/copiar', [EntrenamientoControlador::class, 'copiarPizarraGeneral'])
        ->middleware('base.permiso:ENTRENAMIENTO-SESIONES')
        ->name('entrenamiento.pizarra-general.copiar');

    // Lecturas necesarias para la ficha integral del cliente. La escritura conserva su permiso específico.
    Route::get('ejercicios', [EntrenamientoControlador::class, 'ejercicios'])
        ->middleware('base.permiso:ENTRENAMIENTO-EJERCICIOS,GIMNASIO-DEPORTISTAS')
        ->name('entrenamiento.ejercicios.index');
    Route::middleware(['base.permiso:ENTRENAMIENTO-EJERCICIOS'])->group(function (): void {
        Route::post('ejercicios/{id}/video', [EntrenamientoControlador::class, 'subirVideoEjercicio'])->whereNumber('id')->name('entrenamiento.ejercicios.video');
        Route::post('ejercicios', [EntrenamientoControlador::class, 'guardarEjercicio'])->name('entrenamiento.ejercicios.store');
        Route::put('ejercicios/{id}', [EntrenamientoControlador::class, 'guardarEjercicio'])->name('entrenamiento.ejercicios.update');
    });

    Route::get('planes', [EntrenamientoControlador::class, 'planes'])
        ->middleware('base.permiso:ENTRENAMIENTO-PLANES,GIMNASIO-DEPORTISTAS')
        ->name('entrenamiento.planes.index');
    Route::middleware(['base.permiso:ENTRENAMIENTO-PLANES'])->group(function (): void {
        Route::post('planes', [EntrenamientoControlador::class, 'guardarPlan'])->name('entrenamiento.planes.store');
        Route::put('planes/{id}', [EntrenamientoControlador::class, 'guardarPlan'])->name('entrenamiento.planes.update');
    });

    Route::get('rutinas', [EntrenamientoControlador::class, 'rutinas'])
        ->middleware('base.permiso:ENTRENAMIENTO-RUTINAS,GIMNASIO-DEPORTISTAS')
        ->name('entrenamiento.rutinas.index');
    Route::middleware(['base.permiso:ENTRENAMIENTO-RUTINAS'])->group(function (): void {
        Route::post('rutinas', [EntrenamientoControlador::class, 'guardarRutina'])->name('entrenamiento.rutinas.store');
        Route::put('rutinas/{id}', [EntrenamientoControlador::class, 'guardarRutina'])->name('entrenamiento.rutinas.update');
    });

    // Armar rutina (plan del cliente o rutina modelo): un día completo por vez y copia de días o semanas.
    Route::get('planes/{id}/rutina', [EntrenamientoControlador::class, 'rutinaDelPlan'])->whereNumber('id')
        ->middleware('base.permiso:ENTRENAMIENTO-RUTINAS,ENTRENAMIENTO-PLANES')
        ->name('entrenamiento.planes.rutina');
    Route::middleware(['base.permiso:ENTRENAMIENTO-RUTINAS'])->group(function (): void {
        Route::put('planes/{id}/rutina/dia', [EntrenamientoControlador::class, 'guardarDiaRutina'])->whereNumber('id')->name('entrenamiento.planes.rutina.dia');
        Route::post('planes/{id}/rutina/copiar', [EntrenamientoControlador::class, 'copiarRutina'])->whereNumber('id')->name('entrenamiento.planes.rutina.copiar');
        Route::post('planes/{id}/duplicar', [EntrenamientoControlador::class, 'duplicarPlan'])->whereNumber('id')->name('entrenamiento.planes.duplicar');

        // Rutinas modelo por membresía y sexo.
        Route::get('rutinas-modelo', [EntrenamientoControlador::class, 'modelos'])->name('entrenamiento.rutinas-modelo.index');
        Route::post('rutinas-modelo', [EntrenamientoControlador::class, 'guardarModelo'])->name('entrenamiento.rutinas-modelo.store');
        Route::put('rutinas-modelo/{id}', [EntrenamientoControlador::class, 'guardarModelo'])->whereNumber('id')->name('entrenamiento.rutinas-modelo.update');
        Route::post('rutinas-modelo/{id}/asignar', [EntrenamientoControlador::class, 'asignarModelo'])->whereNumber('id')->name('entrenamiento.rutinas-modelo.asignar');
    });

    Route::get('evaluaciones-fisicas/deportistas', [PruebasRendimientoControlador::class, 'deportistas'])
        ->middleware('base.permiso:ENTRENAMIENTO-EVALUACIONES');
    Route::get('deportistas/{id}/pruebas-rendimiento', [PruebasRendimientoControlador::class, 'listar'])
        ->middleware('base.permiso:ENTRENAMIENTO-EVALUACIONES')->whereNumber('id');
    Route::post('deportistas/{id}/pruebas-rendimiento', [PruebasRendimientoControlador::class, 'guardar'])
        ->middleware('base.permiso:ENTRENAMIENTO-EVALUACIONES-CREAR')->whereNumber('id');
    Route::put('deportistas/{id}/pruebas-rendimiento/{registro}', [PruebasRendimientoControlador::class, 'actualizar'])
        ->middleware('base.permiso:ENTRENAMIENTO-EVALUACIONES-EDITAR')->whereNumber('id')->whereNumber('registro');
    Route::delete('deportistas/{id}/pruebas-rendimiento/{registro}', [PruebasRendimientoControlador::class, 'anular'])
        ->middleware('base.permiso:ENTRENAMIENTO-EVALUACIONES-ANULAR')->whereNumber('id')->whereNumber('registro');

    Route::get('registros-rm', [EntrenamientoControlador::class, 'rm'])
        ->middleware('base.permiso:ENTRENAMIENTO-RM,GIMNASIO-DEPORTISTAS')
        ->name('entrenamiento.rm.index');
    Route::get('registros-rm/ultimos', [EntrenamientoControlador::class, 'ultimosRm'])
        ->middleware('base.permiso:ENTRENAMIENTO-RM,GIMNASIO-DEPORTISTAS')
        ->name('entrenamiento.rm.ultimos');
    Route::middleware(['base.permiso:ENTRENAMIENTO-RM'])->group(function (): void {
        // Varios ejercicios de una vez (RM inicial o prueba de fin de mes) y su evolución.
        Route::get('deportistas/{id}/rm', [PruebaRmControlador::class, 'evolucion'])->whereNumber('id')->name('entrenamiento.rm.evolucion');
        Route::post('deportistas/{id}/rm', [PruebaRmControlador::class, 'guardar'])->whereNumber('id')->name('entrenamiento.rm.prueba');
        Route::post('registros-rm', [EntrenamientoControlador::class, 'guardarRm'])->name('entrenamiento.rm.store');
        Route::put('registros-rm/{id}', [EntrenamientoControlador::class, 'guardarRm'])->name('entrenamiento.rm.update');
    });

    Route::get('progreso', [EntrenamientoControlador::class, 'progreso'])
        ->middleware('base.permiso:ENTRENAMIENTO-PROGRESO,GIMNASIO-DEPORTISTAS')
        ->name('entrenamiento.progreso.index');
    Route::middleware(['base.permiso:ENTRENAMIENTO-PROGRESO'])->group(function (): void {
        Route::post('progreso', [EntrenamientoControlador::class, 'guardarProgreso'])->name('entrenamiento.progreso.store');
        Route::put('progreso/{id}', [EntrenamientoControlador::class, 'guardarProgreso'])->name('entrenamiento.progreso.update');
    });
});
