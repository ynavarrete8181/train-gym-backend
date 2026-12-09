<?php

namespace App\Http\Controllers\Api\Membresias\Web;

use App\Http\Controllers\Controller;
use App\Services\Membresias\PlanServicio;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PlanControlador extends Controller
{
    protected PlanServicio $planServicio;

    public function __construct(PlanServicio $planServicio)
    {
        $this->planServicio = $planServicio;
    }

    public function index(Request $request)
    {
        $planes = DB::table('membresias.planes')
            ->orderBy('nombre')
            ->paginate($request->input('per_page', 10));

        $ids = collect($planes->items())->pluck('id')->all();
        $precios = DB::table('membresias.plan_precios_sede as pps')
            ->join('institucional.sedes as s', 's.id_sede', '=', 'pps.sede_id')
            ->whereIn('pps.plan_id', $ids)
            ->where('pps.activo', true)
            ->select('pps.*', 's.nombre as sede_nombre')
            ->get()
            ->groupBy('plan_id');

        $servicios = DB::table('membresias.plan_servicios as ps')
            ->join('servicios.servicios as s', 's.id', '=', 'ps.servicio_id')
            ->leftJoin('servicios.categorias_servicio as c', 'c.id', '=', 's.categoria_id')
            ->whereIn('ps.plan_id', $ids)
            ->where('ps.activo', true)
            ->select('ps.plan_id', 's.id', 's.nombre', 's.duracion_minutos', 'c.nombre as categoria')
            ->orderBy('s.nombre')
            ->get()
            ->groupBy('plan_id');

        $items = collect($planes->items())->map(function ($plan) use ($precios, $servicios) {
            $plan->precios_sede = $precios->get($plan->id, collect())->values();
            $plan->servicios = $servicios->get($plan->id, collect())->values();
            $plan->servicio_ids = $plan->servicios->pluck('id')->map(fn ($id) => (int) $id)->values();
            $plan->modalidades = $this->planServicio->modalidadesDelPlan((int) $plan->id);
            $plan->configuracion_completa = $plan->servicios->isNotEmpty()
                && (! $plan->requiere_modalidades || $plan->modalidades->where('activo', true)->isNotEmpty())
                && (! $plan->requiere_pago || (float) $plan->precio_base > 0 || $plan->precios_sede->isNotEmpty() || $plan->modalidades->contains(fn ($modalidad) => (float) $modalidad->precio_base > 0));
            return $plan;
        });

        return ApiResponse::exito('Planes consultados', $items, [
            'pagina_actual' => $planes->currentPage(),
            'por_pagina' => $planes->perPage(),
            'total' => $planes->total(),
            'ultima_pagina' => $planes->lastPage(),
        ]);
    }

    public function serviciosCatalogo()
    {
        $servicios = DB::table('servicios.servicios as s')
            ->leftJoin('servicios.categorias_servicio as c', 'c.id', '=', 's.categoria_id')
            ->where('s.activo', true)
            ->orderBy('c.nombre')
            ->orderBy('s.nombre')
            ->get([
                's.id',
                's.nombre',
                's.duracion_minutos',
                'c.nombre as categoria',
            ]);

        return ApiResponse::exito('Servicios disponibles para planes consultados.', $servicios);
    }

    public function store(Request $request)
    {
        $validados = $this->validar($request);
        $plan = $this->planServicio->crear($validados);

        return ApiResponse::exito('Plan creado correctamente.', (array) $plan, [], 201);
    }

    public function show($id)
    {
        $plan = DB::table('membresias.planes')->where('id', $id)->first();

        if (! $plan) {
            return response()->json(['mensaje' => 'Plan no encontrado'], 404);
        }

        $plan->precios_sede = DB::table('membresias.plan_precios_sede as pps')
            ->join('institucional.sedes as s', 's.id_sede', '=', 'pps.sede_id')
            ->where('pps.plan_id', $id)
            ->where('pps.activo', true)
            ->select('pps.*', 's.nombre as sede_nombre')
            ->get();

        $plan->servicios = DB::table('membresias.plan_servicios as ps')
            ->join('servicios.servicios as s', 's.id', '=', 'ps.servicio_id')
            ->leftJoin('servicios.categorias_servicio as c', 'c.id', '=', 's.categoria_id')
            ->where('ps.plan_id', $id)
            ->where('ps.activo', true)
            ->orderBy('s.nombre')
            ->get(['s.id', 's.nombre', 's.duracion_minutos', 'c.nombre as categoria']);
        $plan->servicio_ids = $plan->servicios->pluck('id')->map(fn ($servicioId) => (int) $servicioId)->values();
        $plan->modalidades = $this->planServicio->modalidadesDelPlan((int) $id);

        return ApiResponse::exito('Plan consultado.', (array) $plan);
    }

    public function update(Request $request, $id)
    {
        $plan = DB::table('membresias.planes')->where('id', $id)->first();

        if (! $plan) {
            return response()->json(['mensaje' => 'Plan no encontrado'], 404);
        }

        $validados = $this->validar($request, (int) $id);
        $planActualizado = $this->planServicio->actualizar($id, $validados);

        return ApiResponse::exito('Plan actualizado correctamente.', (array) $planActualizado);
    }

    public function modalidades(int $id)
    {
        $plan = DB::table('membresias.planes')->where('id', $id)->first();
        if (! $plan) {
            return response()->json(['mensaje' => 'Plan no encontrado'], 404);
        }

        return ApiResponse::exito(
            'Modalidades consultadas.',
            $this->planServicio->modalidadesDelPlan((int) $id)->values()
        );
    }

    /**
     * Historial de tarifas de una modalidad por sede, armado con sus versiones guardadas:
     * cada tramo dice desde cuándo y hasta cuándo rigió un precio, y quién lo cambió.
     */
    public function historialTarifas(int $id, int $modalidadId)
    {
        $versiones = DB::table('membresias.plan_modalidad_versiones as v')
            ->leftJoin('seguridad.users as u', 'u.id', '=', 'v.usuario_id')
            ->where('v.plan_id', $id)->where('v.modalidad_id', $modalidadId)
            ->orderBy('v.version')->get(['v.version', 'v.registrado_at', 'v.condiciones_nuevas', 'u.name as usuario']);
        $sedes = DB::table('institucional.sedes')->pluck('nombre', 'id_sede');
        $tramos = [];
        $abiertos = [];
        foreach ($versiones as $v) {
            $precios = collect(json_decode((string) $v->condiciones_nuevas, true)['precios_sede'] ?? [])
                ->filter(fn ($p) => ($p['activo'] ?? true))
                ->mapWithKeys(fn ($p) => [(int) $p['sede_id'] => round((float) $p['precio'], 2)]);
            foreach ($abiertos as $sedeId => $indice) {
                if (! $precios->has($sedeId) || $precios[$sedeId] !== $tramos[$indice]['precio']) {
                    $tramos[$indice]['vigente_hasta'] = $v->registrado_at;
                    unset($abiertos[$sedeId]);
                }
            }
            foreach ($precios as $sedeId => $precio) {
                if (! isset($abiertos[$sedeId])) {
                    $tramos[] = ['sede_id' => $sedeId, 'sede_nombre' => $sedes[$sedeId] ?? 'Sede', 'precio' => $precio,
                        'vigente_desde' => $v->registrado_at, 'vigente_hasta' => null, 'usuario' => $v->usuario];
                    $abiertos[$sedeId] = array_key_last($tramos);
                }
            }
        }
        usort($tramos, fn ($a, $b) => [$a['sede_nombre'], $b['vigente_desde']] <=> [$b['sede_nombre'], $a['vigente_desde']]);
        return ApiResponse::exito('Historial de tarifas.', $tramos);
    }

    public function storeModalidad(Request $request, int $id)
    {
        $datos = $this->validarModalidad($request);
        $modalidad = $this->planServicio->guardarModalidad($id, $datos);

        return ApiResponse::exito('Modalidad creada correctamente.', (array) $modalidad, [], 201);
    }

    public function updateModalidad(Request $request, int $id, int $modalidadId)
    {
        $datos = $this->validarModalidad($request, $modalidadId, $id);
        $antes = DB::table('membresias.plan_modalidad_precios_sede')->where('modalidad_id', $modalidadId)->pluck('precio', 'sede_id');
        $modalidad = DB::transaction(function () use ($request, $id, $datos, $modalidadId, $antes) {
            $modalidad = $this->planServicio->guardarModalidad($id, $datos, $modalidadId);
            // Opcional: los contratos vigentes renuevan con la tarifa nueva (no cambia su período actual).
            if ($request->boolean('aplicar_vigentes')) {
                $despues = DB::table('membresias.plan_modalidad_precios_sede')->where('modalidad_id', $modalidadId)->where('activo', true)->pluck('precio', 'sede_id');
                $cambios = $despues->filter(fn ($precio, $sede) => ! isset($antes[$sede]) || abs((float) $antes[$sede] - (float) $precio) > 0.009);
                if ($cambios->isNotEmpty()) {
                    $sedes = DB::table('institucional.sedes')->pluck('nombre', 'id_sede');
                    $detalle = $cambios->map(fn ($p, $sede) => ($sedes[$sede] ?? 'Sede') . ': $' . number_format((float) ($antes[$sede] ?? 0), 2) . ' → $' . number_format((float) $p, 2))->implode(', ');
                    app(\App\Services\Membresias\ContratoMembresiaServicio::class)->aplicarTarifaEnRenovacion(
                        $this->contratosVigentes($modalidadId, $cambios->keys()->all())->pluck('id')->all(),
                        'Por cambio de tarifa de ' . ($modalidad->nombre ?? 'la modalidad') . ' (' . $detalle . '): la próxima renovación usará la tarifa vigente.',
                        (int) $request->user()->id
                    );
                }
            }
            return $modalidad;
        });

        return ApiResponse::exito('Modalidad actualizada correctamente.', (array) $modalidad);
    }

    /** Contratos vigentes de una modalidad cuya sede principal está entre las indicadas (para el aviso de cambio de tarifa). */
    public function contratosVigentesModalidad(Request $request, int $id, int $modalidadId)
    {
        $sedes = array_map('intval', (array) $request->query('sedes', []));
        return ApiResponse::exito('Contratos vigentes.', $this->contratosVigentes($modalidadId, $sedes)->values());
    }

    private function contratosVigentes(int $modalidadId, array $sedes)
    {
        return DB::table('membresias.membresias as m')
            ->join('membresias.planes as p', 'p.id', '=', 'm.plan_id')
            ->leftJoin('institucional.sedes as s', 's.id_sede', '=', 'm.sede_id')
            ->leftJoin('clientes.deportistas as d', 'd.id', '=', 'm.deportista_id')
            ->leftJoin('personas.personas as pe', 'pe.id', '=', 'd.persona_id')
            ->leftJoin('seguridad.users as u', 'u.id', '=', 'd.usuario_id')
            ->where('m.modalidad_id', $modalidadId)
            ->where('p.tipo_producto', '!=', 'PASE_DIARIO')
            ->whereIn('m.estado', ['ACTIVA', 'PENDIENTE_PAGO', 'CONGELADA'])
            ->when($sedes, fn ($q) => $q->whereIn('m.sede_id', $sedes))
            ->orderBy('m.fecha_fin')
            ->get(['m.id', 'm.codigo_contrato', 'm.precio_aplicado', 'm.fecha_fin', 'm.precio_renovacion_modo', 's.nombre as sede_nombre',
                DB::raw("COALESCE(NULLIF(TRIM(pe.nombre_completo), ''), u.name, d.codigo_deportista) as cliente")]);
    }

    private function validar(Request $request, ?int $id = null): array
    {
        $datos = $request->validate([
            'codigo' => 'nullable|string|max:50|unique:pgsql.membresias.planes,codigo' . ($id ? ',' . $id : ''),
            'nombre' => 'required|string|max:150',
            'descripcion' => 'nullable|string',
            'tipo_duracion' => 'required|string|max:20|in:DIAS,MESES,ANIOS',
            'duracion' => 'required|integer|min:1',
            'precio_base' => 'required|numeric|min:0',
            'tarifa_inscripcion' => 'nullable|numeric|min:0',
            'tipo_producto' => 'required|string|in:MEMBRESIA,PASE_DIARIO,PAQUETE_VISITAS,PAQUETE_SESIONES',
            'tipo_cobro' => 'required|string|in:PAGO_UNICO,RECURRENTE',
            'generar_venta' => 'boolean',
            'requiere_pago' => 'boolean',
            'requiere_entrenador' => 'boolean',
            'permite_consumidor_final' => 'boolean',
            'renovable' => 'boolean',
            'requiere_modalidades' => 'boolean',
            'activo' => 'boolean',
            'precios_sede' => 'nullable|array',
            'precios_sede.*.sede_id' => 'required|distinct|exists:pgsql.institucional.sedes,id_sede',
            'precios_sede.*.precio' => 'required|numeric|min:0',
            'servicio_ids' => 'nullable|array',
            'servicio_ids.*' => 'required|integer|distinct|exists:pgsql.servicios.servicios,id',
            'modalidades' => 'nullable|array',
            'modalidades.*.id' => 'nullable|integer',
            'modalidades.*.codigo' => 'nullable|string|max:60',
            'modalidades.*.nombre' => 'required_with:modalidades|string|max:120',
            'modalidades.*.descripcion' => 'nullable|string|max:1000',
            'modalidades.*.dias_por_semana' => 'nullable|integer|min:1|max:7',
            'modalidades.*.usos_por_semana' => 'nullable|integer|min:1|max:30',
            'modalidades.*.uso_ilimitado' => 'boolean',
            'modalidades.*.tipo_duracion' => 'required_with:modalidades|string|in:DIAS,SEMANAS,MESES,ANIOS',
            'modalidades.*.duracion' => 'required_with:modalidades|integer|min:1|max:365',
            'modalidades.*.precio_base' => 'required_with:modalidades|numeric|min:0',
            'modalidades.*.tarifa_inscripcion' => 'nullable|numeric|min:0',
            'modalidades.*.modelo_cobro' => 'required_with:modalidades|string|in:FIJO_POR_PERIODO,PRORRATEO_POR_SEMANAS_UTILIZADAS',
            'modalidades.*.momento_cobro' => 'required_with:modalidades|string|in:ANTICIPADO,VENCIDO',
            'modalidades.*.permite_prorrateo' => 'boolean',
            'modalidades.*.permite_extension' => 'boolean',
            'modalidades.*.extension_automatica' => 'boolean',
            'modalidades.*.permite_rollover' => 'boolean',
            'modalidades.*.activo' => 'boolean',
            'modalidades.*.precios_sede' => 'nullable|array',
            'modalidades.*.precios_sede.*.sede_id' => 'required|integer|exists:pgsql.institucional.sedes,id_sede',
            'modalidades.*.precios_sede.*.precio' => 'required|numeric|min:0',
        ]);

        // La misma sede puede tener un precio por cada modalidad, pero no
        // puede repetirse dentro de la lista de precios de UNA modalidad.
        foreach (($datos['modalidades'] ?? []) as $indice => $modalidad) {
            $sedes = collect($modalidad['precios_sede'] ?? [])
                ->pluck('sede_id')
                ->map(fn ($sedeId) => (string) $sedeId);
            if ($sedes->count() !== $sedes->unique()->count()) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    "modalidades.{$indice}.precios_sede" =>
                        'No se puede repetir una sede dentro de las tarifas de una misma modalidad.',
                ]);
            }
        }

        if (($datos['tipo_producto'] ?? null) === 'PASE_DIARIO') {
            $datos['tipo_cobro'] = 'PAGO_UNICO';
            $datos['tipo_duracion'] = 'DIAS';
            $datos['duracion'] = 1;
            $datos['tarifa_inscripcion'] = 0;
            $datos['renovable'] = false;
        }

        $requiereModalidades = (bool) ($datos['requiere_modalidades'] ?? false);
        if ($requiereModalidades) {
            $datos['tipo_duracion'] = 'DIAS';
            $datos['duracion'] = 1;
            $datos['precio_base'] = 0;
            $datos['tarifa_inscripcion'] = 0;
            $datos['precios_sede'] = [];
        }

        $modalidades = collect($datos['modalidades'] ?? [])->map(function (array $modalidad): array {
            $usoIlimitado = (bool) ($modalidad['uso_ilimitado'] ?? false);

            if ($usoIlimitado) {
                $modalidad['dias_por_semana'] = null;
                $modalidad['usos_por_semana'] = null;
            } elseif (empty($modalidad['dias_por_semana']) || empty($modalidad['usos_por_semana'])) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'modalidades' => 'Cada modalidad debe definir días y usos permitidos por semana.',
                ]);
            }

            if (($modalidad['modelo_cobro'] ?? null) === 'PRORRATEO_POR_SEMANAS_UTILIZADAS') {
                $modalidad['permite_prorrateo'] = true;
                $modalidad['momento_cobro'] = 'VENCIDO';
            } else {
                $modalidad['permite_prorrateo'] = false;
            }

            if (($modalidad['extension_automatica'] ?? false) && ! ($modalidad['permite_extension'] ?? false)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'modalidades' => 'Para extender automáticamente una modalidad, primero debe permitirse la extensión.',
                ]);
            }

            return $modalidad;
        })->values()->all();

        if ($requiereModalidades && empty($modalidades)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'modalidades' => 'Agrega al menos una modalidad para este plan.',
            ]);
        }

        $datos['modalidades'] = $requiereModalidades ? $modalidades : [];

        $requiereEntrenador = (bool) ($datos['requiere_entrenador'] ?? false);

        // Cobrar a consumidor final solo cabe en un pase diario sin entrenador:
        // es una entrada de un día, sin contrato ni horario asignado.
        if (! empty($datos['permite_consumidor_final'])
            && (($datos['tipo_producto'] ?? null) !== 'PASE_DIARIO' || $requiereEntrenador)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'permite_consumidor_final' => 'Solo un pase diario sin entrenador se puede cobrar a consumidor final.',
            ]);
        }

        $servicioIds = collect($datos['servicio_ids'] ?? [])
            ->map(fn ($servicioId) => (int) $servicioId)
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (($datos['activo'] ?? true) && empty($servicioIds)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'servicio_ids' => 'Selecciona al menos un servicio incluido antes de activar el plan.',
            ]);
        }

        if (! empty($servicioIds)) {
            $serviciosActivos = DB::table('servicios.servicios')
                ->whereIn('id', $servicioIds)
                ->where('activo', true)
                ->count();

            if ($serviciosActivos !== count($servicioIds)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'servicio_ids' => 'Todos los servicios incluidos deben estar activos.',
                ]);
            }
        }

        $datos['servicio_ids'] = $servicioIds;

        if ($id) {
            unset($datos['codigo']);
        } elseif (empty($datos['codigo'])) {
            unset($datos['codigo']);
        }

        return $datos;
    }

    private function validarModalidad(Request $request, ?int $modalidadId = null, ?int $planId = null): array
    {
        $unique = 'unique:pgsql.membresias.plan_modalidades,codigo';
        if ($modalidadId) {
            $unique .= ',' . $modalidadId;
        }

        $datos = $request->validate([
            'codigo' => ['nullable', 'string', 'max:60', $unique],
            'nombre' => 'required|string|max:120',
            'descripcion' => 'nullable|string|max:1000',
            'dias_por_semana' => 'nullable|integer|min:1|max:7|required_if:uso_ilimitado,false',
            'usos_por_semana' => 'nullable|integer|min:1|max:30|required_if:uso_ilimitado,false',
            'uso_ilimitado' => 'boolean',
            'tipo_duracion' => 'required|string|in:DIAS,SEMANAS,MESES,ANIOS',
            'duracion' => 'required|integer|min:1|max:365',
            'precio_base' => 'required|numeric|min:0',
            'tarifa_inscripcion' => 'nullable|numeric|min:0',
            'modelo_cobro' => 'required|string|in:FIJO_POR_PERIODO,PRORRATEO_POR_SEMANAS_UTILIZADAS',
            'momento_cobro' => 'required|string|in:ANTICIPADO,VENCIDO',
            'permite_prorrateo' => 'boolean',
            'permite_extension' => 'boolean',
            'extension_automatica' => 'boolean',
            'permite_rollover' => 'boolean',
            'activo' => 'boolean',
            'precios_sede' => 'nullable|array',
            'precios_sede.*.sede_id' => 'required|integer|distinct|exists:pgsql.institucional.sedes,id_sede',
            'precios_sede.*.precio' => 'required|numeric|min:0',
        ]);

        if (($datos['modelo_cobro'] ?? null) === 'PRORRATEO_POR_SEMANAS_UTILIZADAS') {
            $datos['permite_prorrateo'] = true;
            $datos['momento_cobro'] = 'VENCIDO';
        }

        if (($datos['uso_ilimitado'] ?? false) === true) {
            $datos['dias_por_semana'] = null;
            $datos['usos_por_semana'] = null;
        }

        if (($datos['extension_automatica'] ?? false) && ! ($datos['permite_extension'] ?? false)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'extension_automatica' => 'Para extender automáticamente, primero debe permitirse la extensión.',
            ]);
        }

        return $datos;
    }
}
