<?php

namespace App\Http\Controllers\Api\Entrenamiento\Web;

use App\Http\Controllers\Controller;
use App\Services\Entrenamiento\DuplicarPlanServicio;
use App\Services\Entrenamiento\EntrenamientoServicio;
use App\Services\Equipo\AlcanceEntrenadorServicio;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EntrenamientoControlador extends Controller
{
    public function __construct(private readonly EntrenamientoServicio $entrenamiento, private readonly AlcanceEntrenadorServicio $alcance) {}

    /** Los planes personales solo los ve quien planifica y quien entrena a esa persona. */
    private function limitar(): \Closure
    {
        return fn ($consulta, string $columna) => $this->alcance->limitar($consulta, request()->user(), $columna);
    }

    private function autorizarPlan(int $planId): void
    {
        $deportistaId = DB::table('entrenamiento.planes')->where('id', $planId)->value('cliente_id');
        if ($deportistaId) {
            $this->alcance->autorizar(request()->user(), (int) $deportistaId);
        }
    }

    public function ejercicios(Request $request)
    {
        return $this->respuestaPaginada('Ejercicios consultados.', $this->entrenamiento->listarEjercicios($request->all()));
    }

    public function sesiones(Request $request)
    {
        return $this->respuestaPaginada('Sesiones de entrenamiento consultadas.', $this->entrenamiento->listarSesiones($request->all(), $this->limitar()));
    }

    public function pizarra(Request $request)
    {
        $datos = $request->validate([
            'plan_id' => 'required|integer|exists:pgsql.entrenamiento.planes,id',
            'semana' => 'nullable|integer|min:1|max:52',
            'dia' => 'required|in:LUNES,MARTES,MIERCOLES,JUEVES,VIERNES,SABADO,DOMINGO',
        ]);

        $this->autorizarPlan((int) $datos['plan_id']);

        return ApiResponse::exito('Pizarra de entrenamiento consultada.', $this->entrenamiento->obtenerPizarra((int) $datos['plan_id'], isset($datos['semana']) ? (int) $datos['semana'] : null, $datos['dia']));
    }

    public function pizarraGeneral(Request $request)
    {
        $datos = $request->validate(['sede_id' => 'required|integer|exists:pgsql.institucional.sedes,id_sede', 'fecha' => 'required|date']);

        return ApiResponse::exito('Pizarra general consultada.', $this->entrenamiento->obtenerPizarraGeneral((int) $datos['sede_id'], $datos['fecha']));
    }

    public function guardarPizarraGeneral(Request $request)
    {
        $datos = $request->validate([
            'sede_id' => 'required|integer|exists:pgsql.institucional.sedes,id_sede',
            'fecha' => 'required|date',
            'nombre' => 'required|string|max:150',
            'objetivo' => 'nullable|string|max:250',
            'ejercicios' => 'required|array|min:1|max:40',
            'ejercicios.*.ejercicio_id' => 'required|integer|exists:pgsql.entrenamiento.ejercicios,id',
            'ejercicios.*.bloque' => 'nullable|string|max:80',
            'ejercicios.*.series' => 'required|integer|min:1|max:20',
            'ejercicios.*.repeticiones' => 'nullable|string|max:50',
            'ejercicios.*.tiempo_segundos' => 'nullable|integer|min:1|max:3600',
            'ejercicios.*.descanso_segundos' => 'nullable|integer|min:0|max:600',
            'ejercicios.*.indicaciones' => 'nullable|string|max:500',
        ]);

        return ApiResponse::exito('Pizarra del día guardada.', $this->entrenamiento->guardarPizarraGeneral($datos));
    }

    public function copiarPizarraGeneral(Request $request)
    {
        $datos = $request->validate([
            'sede_origen' => 'required|integer|exists:pgsql.institucional.sedes,id_sede',
            'fecha_origen' => 'required|date',
            'sede_destino' => 'required|integer|exists:pgsql.institucional.sedes,id_sede',
            'fecha_destino' => 'required|date',
        ]);

        return ApiResponse::exito('Pizarra copiada.', $this->entrenamiento->copiarPizarraGeneral(
            (int) $datos['sede_origen'], $datos['fecha_origen'], (int) $datos['sede_destino'], $datos['fecha_destino']));
    }

    public function guardarEjercicio(Request $request, ?int $id = null)
    {
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'max:150', Rule::unique('pgsql.entrenamiento.ejercicios', 'nombre')->ignore($id)],
            'grupo_muscular' => ['required', 'string', Rule::in(config('entrenamiento.grupos_musculares'))],
            'equipamiento' => ['required', 'string', Rule::in(config('entrenamiento.equipamientos'))],
            'tipo_entrenamiento' => ['nullable', 'string', Rule::in(config('entrenamiento.tipos_entrenamiento'))],
            'instrucciones' => 'nullable|string',
            'url_recurso' => ['nullable', 'url', 'max:2000', 'regex:/^https:\/\//i'],
            'mide_rm' => 'sometimes|boolean',
            'activo' => 'boolean',
        ], [
            'nombre.required' => 'Escribe el nombre del ejercicio.',
            'nombre.unique' => 'Ya existe un ejercicio con ese nombre.',
            'grupo_muscular.*' => 'Elige un grupo muscular de la lista.',
            'equipamiento.*' => 'Elige un equipamiento de la lista.',
            'tipo_entrenamiento.*' => 'Elige un tipo de entrenamiento de la lista.',
            'url_recurso.*' => 'El enlace del video debe empezar con https://.',
        ]);

        $anterior = $id ? DB::table('entrenamiento.ejercicios')->where('id', $id)->first() : null;
        if ($id) {
            abort_unless($anterior, 404);
        }
        if (! empty($datos['url_recurso'])) {
            $datos['video_path'] = null;
        }
        $ejercicio = $this->entrenamiento->guardarEjercicio($datos, $id);
        if ($anterior?->video_path && ! empty($datos['url_recurso'])) {
            Storage::disk('public')->delete($anterior->video_path);
        }

        return ApiResponse::exito('Ejercicio guardado correctamente.', (array) $ejercicio, [], $id ? 200 : 201);
    }

    public function subirVideoEjercicio(Request $request, int $id)
    {
        if (! config('entrenamiento.subir_videos')) {
            throw ValidationException::withMessages(['video' => 'La subida de videos no está habilitada en este servidor: pega el enlace de YouTube del ejercicio.']);
        }
        $datos = $request->validate([
            'video' => 'required|file|mimes:mp4,webm,mov|max:51200',
        ]);
        $ejercicio = DB::table('entrenamiento.ejercicios')->where('id', $id)->first();
        abort_unless($ejercicio, 404);
        $ruta = $datos['video']->store('entrenamiento/ejercicios', 'public');
        try {
            DB::table('entrenamiento.ejercicios')->where('id', $id)->update([
                'video_path' => $ruta, 'url_recurso' => null, 'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Storage::disk('public')->delete($ruta);
            throw $e;
        }
        if ($ejercicio->video_path) {
            Storage::disk('public')->delete($ejercicio->video_path);
        }

        return ApiResponse::exito('Video del ejercicio subido correctamente.', [
            'video_url' => Storage::disk('public')->url($ruta),
        ]);
    }

    public function planes(Request $request)
    {
        return $this->respuestaPaginada('Planes consultados.', $this->entrenamiento->listarPlanes($request->all(), $this->limitar()));
    }

    public function guardarPlan(Request $request, ?int $id = null)
    {
        $datos = $request->validate([
            'cliente_id' => 'required|exists:pgsql.clientes.deportistas,id',
            'entrenador_id' => 'nullable|exists:pgsql.seguridad.users,id',
            'nombre' => 'required|string|max:150',
            'sistema' => ['sometimes', 'nullable', Rule::in(config('entrenamiento.sistemas'))],
            'objetivo' => 'nullable|string',
            'fecha_inicio' => 'required|date',
            'fecha_fin' => 'nullable|date|after_or_equal:fecha_inicio',
            'estado' => 'required|string|in:BORRADOR,ACTIVO,PAUSADO,FINALIZADO',
            'observaciones' => 'nullable|string',
        ]);

        $this->alcance->autorizar($request->user(), (int) $datos['cliente_id']);
        $id && $this->autorizarPlan($id);
        // Una pretemporada siempre tiene fecha de fin: es lo que devuelve al deportista a su plan.
        if ($id && empty($datos['fecha_fin']) && DB::table('entrenamiento.planes')->where('id', $id)->value('es_pretemporada')) {
            throw ValidationException::withMessages(['fecha_fin' => 'La pretemporada necesita una fecha de fin.']);
        }

        return ApiResponse::exito('Plan guardado correctamente.', (array) $this->entrenamiento->guardarPlan($datos, $id), [], $id ? 200 : 201);
    }

    /** Editor «Armar rutina»: todas las filas del plan o de la rutina modelo. */
    public function rutinaDelPlan(int $id)
    {
        $this->autorizarPlan($id);

        return ApiResponse::exito('Rutina del plan consultada.', $this->entrenamiento->rutinaDelPlan($id));
    }

    public function guardarDiaRutina(Request $request, int $id)
    {
        $this->autorizarPlan($id);
        $datos = $request->validate([
            'semana' => 'required|integer|min:1|max:52',
            'dia' => 'required|in:'.implode(',', EntrenamientoServicio::DIAS),
            'ejercicios' => 'present|array|max:40',
            'ejercicios.*.id' => 'nullable|integer',
            'ejercicios.*.ejercicio_id' => 'required|integer|exists:pgsql.entrenamiento.ejercicios,id',
            'ejercicios.*.bloque' => 'nullable|string|max:120',
            'ejercicios.*.series' => 'required|integer|min:1|max:20',
            'ejercicios.*.repeticiones' => 'nullable|string|max:50',
            'ejercicios.*.tipo_carga' => 'required|in:LIBRE,KG,PORCENTAJE_RM,RPE',
            'ejercicios.*.carga_objetivo' => 'nullable|numeric|min:0|max:1000',
            'ejercicios.*.descanso_segundos' => 'nullable|integer|min:0|max:3600',
            'ejercicios.*.notas' => 'nullable|string|max:500',
            'ejercicios.*.series_detalle' => 'nullable|array|max:20',
            'ejercicios.*.series_detalle.*' => 'array',
            'ejercicios.*.series_detalle.*.repeticiones' => 'nullable|string|max:50',
            'ejercicios.*.series_detalle.*.carga' => 'nullable|numeric|min:0|max:1000',
            'ejercicios.*.transferencias' => 'sometimes|array|max:5',
            'ejercicios.*.transferencias.*.ejercicio_id' => 'required|integer|exists:pgsql.entrenamiento.ejercicios,id',
            'ejercicios.*.transferencias.*.modo_aplicacion' => 'nullable|in:DESPUES_DE_SERIE,AL_TERMINAR',
            'ejercicios.*.transferencias.*.repeticiones' => 'nullable|string|max:50',
            'ejercicios.*.transferencias.*.tiempo_segundos' => 'nullable|integer|min:1|max:3600',
            'ejercicios.*.transferencias.*.distancia_metros' => 'nullable|numeric|gt:0|max:10000',
            'ejercicios.*.transferencias.*.observaciones' => 'nullable|string|max:500',
        ]);
        foreach ($datos['ejercicios'] as $i => $fila) {
            $transferencias = collect($fila['transferencias'] ?? []);
            if ($transferencias->pluck('ejercicio_id')->duplicates()->isNotEmpty()) {
                throw ValidationException::withMessages(["ejercicios.$i.transferencias" => 'Fila '.($i + 1).': no repitas el mismo ejercicio de transferencia.']);
            }
            if ($transferencias->contains(fn ($t) => blank($t['repeticiones'] ?? null) && blank($t['tiempo_segundos'] ?? null) && blank($t['distancia_metros'] ?? null))) {
                throw ValidationException::withMessages(["ejercicios.$i.transferencias" => 'Fila '.($i + 1).': indica cuántas repeticiones, segundos o metros lleva la transferencia.']);
            }
        }
        $this->validarCargas($datos['ejercicios']);

        return ApiResponse::exito('Día guardado.', $this->entrenamiento->guardarDiaRutina($id, (int) $datos['semana'], $datos['dia'], $datos['ejercicios']));
    }

    public function copiarRutina(Request $request, int $id)
    {
        $this->autorizarPlan($id);
        $datos = $request->validate([
            'semana_origen' => 'required|integer|min:1|max:52',
            'dia_origen' => 'nullable|in:'.implode(',', EntrenamientoServicio::DIAS),
            'destinos' => 'required|array|min:1|max:52',
            'destinos.*.semana' => 'required|integer|min:1|max:52',
            'destinos.*.dia' => 'required_with:dia_origen|nullable|in:'.implode(',', EntrenamientoServicio::DIAS),
            'incremento' => 'nullable|numeric|min:-20|max:20',
        ]);
        $destinos = collect($datos['destinos']);
        $mismoOrigen = $destinos->contains(fn ($d) => (int) $d['semana'] === (int) $datos['semana_origen'] && (empty($datos['dia_origen']) || ($d['dia'] ?? null) === $datos['dia_origen']));
        if ($mismoOrigen) {
            throw ValidationException::withMessages(['destinos' => 'El destino no puede ser el mismo origen.']);
        }

        return ApiResponse::exito('Rutina copiada.', $this->entrenamiento->copiarRutina($id, (int) $datos['semana_origen'], $datos['dia_origen'] ?? null, $datos['destinos'], (float) ($datos['incremento'] ?? 0)));
    }

    public function modelos(Request $request)
    {
        $respuesta = $this->respuestaPaginada('Rutinas modelo consultadas.', $this->entrenamiento->listarModelos($request->all()));
        $cuerpo = $respuesta->getData(true);
        // Tipos de membresía para elegir a quién aplica la rutina modelo.
        $cuerpo['meta']['catalogos']['membresias'] = DB::table('membresias.planes')->where('activo', true)
            ->orderByRaw("CASE WHEN tipo_producto = 'MEMBRESIA' THEN 0 ELSE 1 END")->orderBy('nombre')->get(['id', 'nombre', 'tipo_producto']);

        return response()->json($cuerpo, $respuesta->status());
    }

    public function guardarModelo(Request $request, ?int $id = null)
    {
        $datos = $request->validate([
            'nombre' => 'required|string|max:150',
            'membresia_plan_id' => 'nullable|integer|exists:pgsql.membresias.planes,id',
            'genero' => 'nullable|in:FEMENINO,MASCULINO',
            'sistema' => ['sometimes', 'nullable', Rule::in(config('entrenamiento.sistemas'))],
            'objetivo' => 'nullable|string|max:1000',
            'observaciones' => 'nullable|string|max:1000',
            'estado' => 'required|in:BORRADOR,ACTIVO,PAUSADO',
            'fecha_inicio' => 'nullable|date_format:Y-m-d',
        ]);

        return ApiResponse::exito('Rutina modelo guardada.', (array) $this->entrenamiento->guardarModelo($datos, $id), [], $id ? 200 : 201);
    }

    public function asignarModelo(Request $request, int $id)
    {
        $datos = $request->validate([
            'cliente_id' => 'required|integer|exists:pgsql.clientes.deportistas,id',
            'fecha_inicio' => 'required|date',
            'entrenador_id' => 'nullable|integer|exists:pgsql.seguridad.users,id',
        ]);

        $this->alcance->autorizar($request->user(), (int) $datos['cliente_id']);

        return ApiResponse::exito('Rutina copiada al plan del cliente.', (array) $this->entrenamiento->asignarModelo($id, (int) $datos['cliente_id'], $datos['fecha_inicio'], $datos['entrenador_id'] ?? null), [], 201);
    }

    /** Copia completa de una rutina modelo, un plan personalizado o una pretemporada. */
    public function duplicarPlan(Request $request, int $id, DuplicarPlanServicio $duplicador)
    {
        $this->autorizarPlan($id);
        $datos = $request->validate([
            'destino' => ['required', Rule::in(DuplicarPlanServicio::DESTINOS)],
            'nombre' => 'required|string|max:150',
            'fecha_inicio' => 'required|date_format:Y-m-d',
            'cliente_id' => 'nullable|required_if:destino,PERSONAL,PRETEMPORADA|integer|exists:pgsql.clientes.deportistas,id',
            'entrenador_id' => 'nullable|integer|exists:pgsql.seguridad.users,id',
        ], ['cliente_id.required_if' => 'Elige para qué deportista es la copia.']);
        if (in_array($datos['destino'], ['PERSONAL', 'PRETEMPORADA'], true)) {
            $this->alcance->autorizar($request->user(), (int) $datos['cliente_id']);
        }

        return ApiResponse::exito('Rutina duplicada.', (array) $duplicador->duplicar($id, $datos), [], 201);
    }

    private function validarCargas(array $ejercicios): void
    {
        foreach ($ejercicios as $i => $fila) {
            $tope = match ($fila['tipo_carga']) { 'PORCENTAJE_RM' => 100, 'RPE' => 10, default => 1000 };
            if ((float) ($fila['carga_objetivo'] ?? 0) > $tope) {
                throw ValidationException::withMessages(["ejercicios.$i.carga_objetivo" => 'Fila '.($i + 1).": la carga no puede pasar de {$tope}."]);
            }
            foreach ($fila['series_detalle'] ?? [] as $n => $serie) {
                if ((float) ($serie['carga'] ?? 0) > $tope) {
                    throw ValidationException::withMessages(["ejercicios.$i.series_detalle.$n.carga" => 'Fila '.($i + 1).', serie '.($n + 1).": la carga no puede pasar de {$tope}."]);
                }
            }
        }
    }

    public function rutinas(Request $request)
    {
        return $this->respuestaPaginada('Rutinas consultadas.', $this->entrenamiento->listarRutinas($request->all(), $this->limitar()));
    }

    public function guardarRutina(Request $request, ?int $id = null)
    {
        $datos = $request->validate([
            'plan_id' => 'required|exists:pgsql.entrenamiento.planes,id',
            'ejercicio_id' => 'required|exists:pgsql.entrenamiento.ejercicios,id',
            'semana' => 'required|integer|min:1|max:52',
            'dia' => 'required|string|max:30',
            'bloque' => 'nullable|string|max:120',
            'series' => 'required|integer|min:1|max:50',
            'repeticiones' => 'nullable|string|max:50',
            'carga_objetivo' => 'nullable|numeric|min:0',
            'tipo_carga' => 'required|string|max:30',
            'descanso_segundos' => 'nullable|integer|min:0|max:3600',
            'orden' => 'required|integer|min:1|max:500',
            'notas' => 'nullable|string',
        ]);

        $this->autorizarPlan((int) $datos['plan_id']);
        $id && $this->autorizarPlan((int) DB::table('entrenamiento.rutinas')->where('id', $id)->value('plan_id'));

        return ApiResponse::exito('Rutina guardada correctamente.', (array) $this->entrenamiento->guardarRutina($datos, $id), [], $id ? 200 : 201);
    }

    public function rm(Request $request)
    {
        return $this->respuestaPaginada('Registros RM consultados.', $this->entrenamiento->listarRm($request->all()));
    }

    public function guardarRm(Request $request, ?int $id = null)
    {
        $datos = $request->validate([
            'cliente_id' => 'required|exists:pgsql.clientes.deportistas,id',
            'ejercicio_id' => 'required|exists:pgsql.entrenamiento.ejercicios,id',
            'tipo_registro' => 'required|string|in:INICIAL,DIRECTO,ESTIMADO',
            'peso' => 'required|numeric|gt:0|lte:1000',
            'repeticiones' => 'nullable|integer|min:1|max:10',
            'rm_estimado' => 'nullable|numeric',
            'fecha_registro' => 'required|date',
            'observaciones' => 'nullable|string',
        ]);

        return ApiResponse::exito('Registro RM guardado correctamente.', (array) $this->entrenamiento->guardarRm($datos, $id), [], $id ? 200 : 201);
    }

    public function ultimosRm(Request $request)
    {
        $clienteId = (int) $request->query('cliente_id');
        if (! $clienteId) {
            return response()->json(['mensaje' => 'cliente_id es requerido'], 422);
        }

        return ApiResponse::exito('Últimos RM consultados.', $this->entrenamiento->ultimosRmPorCliente($clienteId));
    }

    public function progreso(Request $request)
    {
        return $this->respuestaPaginada('Progreso consultado.', $this->entrenamiento->listarProgreso($request->all()));
    }

    public function guardarProgreso(Request $request, ?int $id = null)
    {
        $datos = $request->validate([
            'cliente_id' => 'required|exists:pgsql.clientes.deportistas,id',
            'fecha_registro' => 'required|date',
            'peso_kg' => 'nullable|numeric|min:0',
            'talla_cm' => 'nullable|numeric|min:0',
            'cintura_cm' => 'nullable|numeric|min:0',
            'grasa_corporal_pct' => 'nullable|numeric|min:0|max:100',
            'objetivo' => 'nullable|string|max:150',
            'observaciones' => 'nullable|string',
        ]);

        return ApiResponse::exito('Progreso guardado correctamente.', (array) $this->entrenamiento->guardarProgreso($datos, $id), [], $id ? 200 : 201);
    }

    private function respuestaPaginada(string $mensaje, $paginador)
    {
        return ApiResponse::exito($mensaje, $paginador->items(), [
            'pagina_actual' => $paginador->currentPage(),
            'por_pagina' => $paginador->perPage(),
            'total' => $paginador->total(),
            'ultima_pagina' => $paginador->lastPage(),
            'opciones_filtro' => $this->entrenamiento->opcionesFiltro($this->limitar()),
            'catalogos' => $this->entrenamiento->catalogos($this->limitar()),
        ]);
    }
}
