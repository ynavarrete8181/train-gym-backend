<?php

namespace App\Services\Entrenamiento;

use App\Support\FechaNegocio;
use App\Services\Concerns\RegistraAuditoria;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class EntrenamientoServicio
{
    use RegistraAuditoria;

    public function listarEjercicios(array $filtros)
    {
        $query = DB::table('entrenamiento.ejercicios');
        $this->buscar($query, $filtros['busqueda'] ?? null, ['nombre', 'grupo_muscular', 'equipamiento', 'tipo_entrenamiento']);
        $this->filtrarTexto($query, 'nombre', $filtros['nombre'] ?? null);
        $this->filtrarTexto($query, 'grupo_muscular', $filtros['grupo'] ?? null);
        $this->filtrarTexto($query, 'equipamiento', $filtros['equipamiento'] ?? null);
        $this->filtrarTexto($query, DB::raw("COALESCE(tipo_entrenamiento, 'Sin tipo')"), $filtros['tipo'] ?? null);
        $this->filtrarTexto($query, DB::raw("CASE WHEN video_path IS NOT NULL OR NULLIF(url_recurso, '') IS NOT NULL THEN 'Con video' ELSE 'Sin video' END"), $filtros['video'] ?? null);
        $this->filtrarBooleano($query, 'mide_rm', $filtros['rm'] ?? null);
        $this->filtrarBooleano($query, 'activo', $filtros['estado'] ?? null);

        $pagina = $query->orderBy('nombre')->paginate($filtros['per_page'] ?? 5, ['*'], 'page', $filtros['page'] ?? 1);
        $pagina->getCollection()->transform(function ($ejercicio) {
            $ejercicio->video_url = $ejercicio->video_path
                ? Storage::disk('public')->url($ejercicio->video_path)
                : null;

            return $ejercicio;
        });

        return $pagina;
    }

    public function guardarEjercicio(array $datos, ?int $id = null): object
    {
        return $this->guardar('entrenamiento.ejercicios', $datos, $id);
    }

    /** $limitar deja en los listados solo lo que el usuario puede ver (AlcanceEntrenadorServicio). */
    public function listarSesiones(array $filtros, ?\Closure $limitar = null)
    {
        $query = DB::table('entrenamiento.sesiones as s')
            ->join('clientes.deportistas as d', 'd.id', '=', 's.cliente_id')
            ->leftJoin('personas.personas as persona', 'persona.id', '=', 'd.persona_id')
            ->leftJoin('seguridad.users as usuario', 'usuario.id', '=', 'd.usuario_id')
            ->leftJoin('entrenamiento.planes as plan', 'plan.id', '=', 's.plan_id')
            ->leftJoin('entrenamiento.sesiones_ejercicios as se', 'se.sesion_id', '=', 's.id')
            ->select(
                's.*',
                'd.codigo_deportista',
                'plan.nombre as plan_nombre',
                DB::raw("COALESCE(NULLIF(TRIM(persona.nombre_completo), ''), usuario.name) as deportista_nombre"),
                DB::raw('COUNT(DISTINCT se.id) as total_ejercicios'),
                // Avance que registra el cliente desde la app.
                DB::raw('(SELECT COALESCE(SUM(x.series_objetivo), 0) FROM entrenamiento.sesiones_ejercicios x WHERE x.sesion_id = s.id) as series_planificadas'),
                DB::raw('(SELECT COUNT(*) FROM entrenamiento.series_ejecutadas e JOIN entrenamiento.sesiones_ejercicios x ON x.id = e.sesion_ejercicio_id WHERE x.sesion_id = s.id AND e.completada) as series_completadas')
            )
            ->groupBy('s.id', 'd.codigo_deportista', 'plan.nombre', 'persona.nombre_completo', 'usuario.name');

        if (! empty($filtros['busqueda'])) {
            $texto = '%'.mb_strtolower(trim((string) $filtros['busqueda'])).'%';
            $query->where(function ($q) use ($texto): void {
                $q->whereRaw('LOWER(d.codigo_deportista) LIKE ?', [$texto])
                    ->orWhereRaw('LOWER(COALESCE(persona.nombre_completo, usuario.name)) LIKE ?', [$texto])
                    ->orWhereRaw('LOWER(COALESCE(plan.nombre, s.nombre)) LIKE ?', [$texto]);
            });
        }
        $limitar && $limitar($query, 's.cliente_id');
        if (! empty($filtros['estado'])) {
            $query->whereIn('s.estado', (array) $filtros['estado']);
        }

        return $query->orderByDesc('s.fecha_programada')->orderBy('deportista_nombre')
            ->paginate($filtros['per_page'] ?? 10, ['*'], 'page', $filtros['page'] ?? 1);
    }

    /** Sin semana, la que va en curso (la TV la sigue sola). */
    public function obtenerPizarra(int $planId, ?int $semana, string $dia): array
    {
        // También sirve para una rutina modelo (sin cliente): se muestra la prescripción
        // (% del RM, RPE…) sin convertir a kilos, porque cada persona tiene su propio RM.
        $plan = DB::table('entrenamiento.planes as p')
            ->leftJoin('clientes.deportistas as d', 'd.id', '=', 'p.cliente_id')
            ->leftJoin('seguridad.users as u', 'u.id', '=', 'd.usuario_id')
            ->leftJoin('personas.personas as pu', 'pu.id', '=', 'd.persona_id')
            ->leftJoin('membresias.planes as mp', 'mp.id', '=', 'p.membresia_plan_id')
            ->where('p.id', $planId)
            ->first(['p.id', 'p.nombre', 'p.objetivo', 'p.estado', 'p.cliente_id', 'p.es_modelo', 'p.genero', 'p.fecha_inicio', 'mp.nombre as membresia_plan_nombre',
                DB::raw('COALESCE(pu.nombre_completo, u.name, d.codigo_deportista) as deportista_nombre'), 'd.codigo_deportista']);
        abort_unless($plan, 404, 'Plan no encontrado.');
        $plan->semanas = max(1, (int) DB::table('entrenamiento.rutinas')->where('plan_id', $planId)->max('semana'));
        $plan->semana_en_curso = $plan->es_modelo
            ? self::semanaDelGrupo($plan->fecha_inicio, $plan->semanas, now('America/Guayaquil')->toDateString())
            : min($plan->semanas, self::semanaDelPlan($plan->fecha_inicio, now('America/Guayaquil')->toDateString()));
        $semana ??= $plan->semana_en_curso;

        $ultimosRm = $plan->cliente_id ? null : collect();
        $rutinas = DB::table('entrenamiento.rutinas as r')
            ->join('entrenamiento.ejercicios as e', 'e.id', '=', 'r.ejercicio_id')
            ->where('r.plan_id', $planId)->where('r.semana', $semana)->where('r.dia', $dia)
            ->orderBy('r.bloque')->orderBy('r.orden')
            ->get(['r.*', 'e.nombre as ejercicio_nombre', 'e.grupo_muscular', 'e.equipamiento'])
            ->map(function ($rutina) use ($plan, &$ultimosRm): array {
                $ultimosRm ??= $this->ultimosRmPorEjercicio((int) $plan->cliente_id);
                $rmFila = $ultimosRm->get($rutina->ejercicio_id);
                $rm = $rmFila ? (float) $rmFila->rm_estimado : null;
                $conBarra = self::esConBarra($rutina->equipamiento);
                $series = $this->filasSeries($rutina)
                    ->map(function ($serie) use ($rm, $conBarra): array {
                        // Los mismos kilos que ve el deportista: lo que se puede armar con la barra y los discos.
                        $kg = self::cargaArmable($this->cargaSerie($serie, $rm), $conBarra, $serie->tipo_carga);

                        return array_merge((array) $serie, ['carga_kg' => $kg, 'carga_lb' => $kg !== null ? round($kg * self::KG_A_LB, 2) : null,
                            'discos_por_lado' => $conBarra && $kg !== null ? $this->armadoBarra($kg)['discos_por_lado'] : []]);
                    })->values();
                $transferencias = DB::table('entrenamiento.rutina_transferencias as t')
                    ->join('entrenamiento.ejercicios as e', 'e.id', '=', 't.ejercicio_id')
                    ->where('t.rutina_id', $rutina->id)->orderBy('t.orden')
                    ->get(['t.id', 't.modo_aplicacion', 't.observaciones', 'e.nombre as ejercicio_nombre'])
                    ->map(function ($transferencia): array {
                        $transferencia->series = DB::table('entrenamiento.rutina_transferencia_series')
                            ->where('transferencia_id', $transferencia->id)->orderBy('numero_serie')->get();

                        return (array) $transferencia;
                    })->values();

                return array_merge((array) $rutina, ['rm_estimado' => $rm ? (float) $rm : null, 'series_detalle' => $series, 'transferencias' => $transferencias]);
            })->values();

        return ['plan' => $plan, 'semana' => $semana, 'dia' => $dia, 'rutinas' => $rutinas];
    }

    public function obtenerPizarraGeneral(int $sedeId, string $fecha): array
    {
        $pizarra = DB::table('entrenamiento.pizarras_generales as p')
            ->join('institucional.sedes as s', 's.id_sede', '=', 'p.sede_id')
            ->where('p.sede_id', $sedeId)->whereDate('p.fecha', $fecha)
            ->first(['p.*', 's.nombre as sede_nombre']);
        $ejercicios = $pizarra ? DB::table('entrenamiento.pizarra_general_ejercicios as pe')
            ->join('entrenamiento.ejercicios as e', 'e.id', '=', 'pe.ejercicio_id')
            ->where('pe.pizarra_id', $pizarra->id)->orderBy('pe.orden')
            ->get(['pe.*', 'e.nombre as ejercicio_nombre', 'e.grupo_muscular', 'e.equipamiento']) : collect();
        $asistentes = DB::table('membresias.membresias as m')
            ->join('membresias.planes as pl', 'pl.id', '=', 'm.plan_id')
            ->join('clientes.deportistas as d', 'd.id', '=', 'm.deportista_id')
            ->leftJoin('seguridad.users as u', 'u.id', '=', 'd.usuario_id')
            ->leftJoin('personas.personas as pu', 'pu.id', '=', 'd.persona_id')
            ->leftJoin('acceso.asistencias as a', function ($join) use ($fecha): void {
                $join->on('a.membresia_id', '=', 'm.id')->whereRaw(FechaNegocio::diaSql('a.fecha_hora').' = ?', [$fecha]);
            })
            ->where('m.sede_id', $sedeId)->whereDate('m.fecha_inicio', '<=', $fecha)->whereDate('m.fecha_fin', '>=', $fecha)
            ->where(function ($q): void {
                $q->where('pl.tipo_producto', 'PASE_DIARIO')->orWhere('pl.nombre', 'ILIKE', '%pizarra%');
            })
            ->orderByRaw('COALESCE(pu.nombre_completo, u.name)')->get(['m.id as membresia_id', DB::raw('COALESCE(pu.nombre_completo, u.name, d.codigo_deportista) as name'), 'd.codigo_deportista', 'pl.nombre as membresia', 'a.fecha_hora as ingreso_at'])
            ->unique('membresia_id')->values();

        return ['pizarra' => $pizarra, 'ejercicios' => $ejercicios, 'asistentes' => $asistentes, 'fecha' => $fecha];
    }

    /**
     * Guarda la pizarra general de una sede y fecha (una por día): cabecera y
     * lista completa de ejercicios. La edita el entrenador desde la web y la
     * ven en la app los clientes que no tienen un plan propio.
     */
    public function guardarPizarraGeneral(array $datos): array
    {
        $ejercicios = collect($datos['ejercicios'] ?? [])->values();
        if ($ejercicios->pluck('ejercicio_id')->duplicates()->isNotEmpty()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['ejercicios' => 'Un ejercicio no puede repetirse en la misma pizarra.']);
        }

        DB::transaction(function () use ($datos, $ejercicios): void {
            $antes = DB::table('entrenamiento.pizarras_generales')->where('sede_id', $datos['sede_id'])->whereDate('fecha', $datos['fecha'])->first();
            DB::table('entrenamiento.pizarras_generales')->updateOrInsert(
                ['sede_id' => $datos['sede_id'], 'fecha' => $datos['fecha']],
                ['nombre' => $datos['nombre'], 'objetivo' => $datos['objetivo'] ?? null, 'estado' => 'ACTIVA', 'updated_at' => now()] + ($antes ? [] : ['created_at' => now()])
            );
            $pizarra = DB::table('entrenamiento.pizarras_generales')->where('sede_id', $datos['sede_id'])->whereDate('fecha', $datos['fecha'])->first();
            DB::table('entrenamiento.pizarra_general_ejercicios')->where('pizarra_id', $pizarra->id)->delete();
            foreach ($ejercicios as $i => $ejercicio) {
                DB::table('entrenamiento.pizarra_general_ejercicios')->insert([
                    'pizarra_id' => $pizarra->id,
                    'ejercicio_id' => (int) $ejercicio['ejercicio_id'],
                    'bloque' => $ejercicio['bloque'] ?? null,
                    'orden' => $i + 1,
                    'series' => (int) ($ejercicio['series'] ?? 1),
                    'repeticiones' => $ejercicio['repeticiones'] ?? null,
                    'tiempo_segundos' => $ejercicio['tiempo_segundos'] ?? null,
                    'descanso_segundos' => $ejercicio['descanso_segundos'] ?? null,
                    'indicaciones' => $ejercicio['indicaciones'] ?? null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $this->auditar('entrenamiento', $antes ? 'ACTUALIZAR' : 'CREAR', 'entrenamiento.pizarras_generales', $pizarra->id, $antes, $pizarra);
        });

        return $this->obtenerPizarraGeneral((int) $datos['sede_id'], $datos['fecha']);
    }

    /** Copia la pizarra de un día a otro (misma sede o a otra) para no armarla desde cero. */
    public function copiarPizarraGeneral(int $sedeOrigen, string $fechaOrigen, int $sedeDestino, string $fechaDestino): array
    {
        $origen = $this->obtenerPizarraGeneral($sedeOrigen, $fechaOrigen);
        if (! $origen['pizarra']) {
            throw \Illuminate\Validation\ValidationException::withMessages(['fecha_origen' => 'No hay pizarra en esa sede y fecha para copiar.']);
        }

        return $this->guardarPizarraGeneral([
            'sede_id' => $sedeDestino, 'fecha' => $fechaDestino,
            'nombre' => $origen['pizarra']->nombre, 'objetivo' => $origen['pizarra']->objetivo,
            'ejercicios' => $origen['ejercicios']->map(fn ($e) => (array) $e)->all(),
        ]);
    }

    /**
     * Pizarra del día para la app: la de la sede de su pase o membresía
     * vigente hoy. Sin acceso vigente hoy, no se muestra (la entrada la controla el pase).
     */
    public function pizarraDelDia(int $clienteId): array
    {
        $hoy = now('America/Guayaquil')->toDateString();
        $membresia = DB::table('membresias.membresias as m')
            ->join('membresias.planes as p', 'p.id', '=', 'm.plan_id')
            ->where('m.deportista_id', $clienteId)->where('m.estado', 'ACTIVA')
            ->whereDate('m.fecha_inicio', '<=', $hoy)->whereDate('m.fecha_fin', '>=', $hoy)
            ->orderByDesc('m.fecha_inicio')
            ->first(['m.id', 'm.sede_id', 'p.nombre']);
        if (! $membresia) {
            return ['estado' => 'SIN_ACCESO_HOY', 'mensaje' => 'Necesitas un pase o membresía vigente hoy para ver la pizarra del día.', 'pizarra' => null, 'ejercicios' => []];
        }

        $datos = $this->obtenerPizarraGeneral((int) $membresia->sede_id, $hoy);
        if (! $datos['pizarra']) {
            return ['estado' => 'SIN_PIZARRA', 'mensaje' => 'Todavía no se publica la pizarra de hoy en tu sede.', 'pizarra' => null, 'ejercicios' => []];
        }

        // Sin la lista de asistentes: es información de otros clientes.
        return ['estado' => 'DISPONIBLE', 'fecha' => $hoy, 'membresia' => $membresia->nombre, 'pizarra' => $datos['pizarra'], 'ejercicios' => $datos['ejercicios']->values()];
    }

    public function listarPlanes(array $filtros, ?\Closure $limitar = null)
    {
        $query = DB::table('entrenamiento.planes')
            ->join('clientes.deportistas', 'entrenamiento.planes.cliente_id', '=', 'clientes.deportistas.id')
            ->leftJoin('seguridad.users as clientes', 'clientes.deportistas.usuario_id', '=', 'clientes.id')
            ->leftJoin('personas.personas as pcli', 'pcli.id', '=', 'clientes.deportistas.persona_id')
            ->leftJoin('seguridad.users as entrenadores', 'entrenamiento.planes.entrenador_id', '=', 'entrenadores.id')
            ->select('entrenamiento.planes.*', DB::raw("COALESCE(pcli.nombre_completo, clientes.name, clientes.deportistas.codigo_deportista) as cliente_nombre"), 'clientes.deportistas.codigo_deportista', 'entrenadores.name as entrenador_nombre');

        $query->where('entrenamiento.planes.es_modelo', false);
        $limitar && $limitar($query, 'entrenamiento.planes.cliente_id');
        if (! empty($filtros['cliente_id'])) {
            $query->where('entrenamiento.planes.cliente_id', $filtros['cliente_id']);
        }

        $this->buscar($query, $filtros['busqueda'] ?? null, ['entrenamiento.planes.nombre', 'COALESCE(pcli.nombre_completo, clientes.name, clientes.deportistas.codigo_deportista)', 'entrenadores.name', 'entrenamiento.planes.estado']);
        $this->filtrarTexto($query, DB::raw('COALESCE(pcli.nombre_completo, clientes.name, clientes.deportistas.codigo_deportista)'), $filtros['cliente'] ?? null);
        $this->filtrarTexto($query, 'entrenadores.name', $filtros['entrenador'] ?? null);
        $this->filtrarTexto($query, DB::raw("COALESCE(entrenamiento.planes.sistema, 'Sin sistema')"), $filtros['sistema'] ?? null);
        $this->filtrarTexto($query, 'entrenamiento.planes.estado', $filtros['estado'] ?? null);

        return $query->orderByDesc('entrenamiento.planes.created_at')->paginate($filtros['per_page'] ?? 5, ['*'], 'page', $filtros['page'] ?? 1);
    }

    public function guardarPlan(array $datos, ?int $id = null): object
    {
        return $this->obtenerPlan($this->guardarRetornandoId('entrenamiento.planes', $datos, $id));
    }

    /** Barra olímpica del gimnasio, incluida siempre en la carga. */
    private const BARRA_KG = 20.0;

    public const DIAS = ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO', 'DOMINGO'];

    /**
     * Rutina completa de un plan para el editor «Armar rutina»: todas sus filas
     * ordenadas por semana, día y orden, con el nombre del ejercicio.
     */
    public function rutinaDelPlan(int $planId): array
    {
        $plan = $this->obtenerPlan($planId);
        $filas = DB::table('entrenamiento.rutinas as r')
            ->join('entrenamiento.ejercicios as e', 'e.id', '=', 'r.ejercicio_id')
            ->where('r.plan_id', $planId)
            ->orderBy('r.semana')->orderBy('r.orden')->orderBy('r.id')
            ->get(['r.id', 'r.semana', 'r.dia', 'r.bloque', 'r.orden', 'r.ejercicio_id', 'e.nombre as ejercicio_nombre', 'e.grupo_muscular',
                'r.series', 'r.repeticiones', 'r.tipo_carga', 'r.carga_objetivo', 'r.descanso_segundos', 'r.notas']);
        $detalles = $this->detalleSeriesPorRutina($filas->pluck('id')->all());
        $transferencias = $this->transferenciasPorRutina($filas->pluck('id')->all());
        $filas->each(function ($fila) use ($detalles, $transferencias): void {
            $fila->series_detalle = $detalles[$fila->id] ?? null;
            $fila->transferencias = $transferencias[$fila->id] ?? [];
        });

        return ['plan' => $plan, 'semanas' => max(1, (int) $filas->max('semana')), 'rutinas' => $filas->values()];
    }

    /**
     * Guarda un día completo del plan: actualiza las filas que vienen con id, crea las nuevas
     * y quita las que ya no están. Las sesiones ya entrenadas conservan su historial
     * (sesiones_ejercicios copia los objetivos y su rutina_id queda en null).
     */
    public function guardarDiaRutina(int $planId, int $semana, string $dia, array $ejercicios): array
    {
        $this->obtenerPlan($planId);
        DB::transaction(function () use ($planId, $semana, $dia, $ejercicios): void {
            $actuales = DB::table('entrenamiento.rutinas')->where('plan_id', $planId)->where('semana', $semana)->where('dia', $dia)->get()->keyBy('id');
            $conservar = [];
            foreach (array_values($ejercicios) as $i => $fila) {
                // Sin la clave «series_detalle» (cliente anterior) se respeta el detalle ya guardado.
                $enviaDetalle = array_key_exists('series_detalle', $fila);
                [$fila, $detalle] = self::resolverSeries($fila);
                $datos = $this->datosFilaRutina($fila) + ['plan_id' => $planId, 'semana' => $semana, 'dia' => $dia, 'orden' => $i + 1, 'updated_at' => now()];
                $id = isset($fila['id']) ? (int) $fila['id'] : null;
                if ($id && $actuales->has($id)) {
                    $antes = $actuales->get($id);
                    DB::table('entrenamiento.rutinas')->where('id', $id)->update($datos);
                    // Si cambió la prescripción, el detalle por serie (si lo hubiera) dejaría de coincidir.
                    if ($enviaDetalle || $this->cambioPrescripcion($antes, $datos)) {
                        DB::table('entrenamiento.rutina_series')->where('rutina_id', $id)->delete();
                    }
                    $conservar[] = $id;
                } else {
                    $id = DB::table('entrenamiento.rutinas')->insertGetId($datos + ['created_at' => now()]);
                    $conservar[] = $id;
                }
                if ($detalle) {
                    $this->insertarDetalleSeries($id, $datos, $detalle);
                }
                if (array_key_exists('transferencias', $fila)) {
                    $this->guardarTransferencias($id, $datos['series'], $fila['transferencias'] ?? []);
                }
            }
            $quitar = $actuales->keys()->diff($conservar)->values();
            if ($quitar->isNotEmpty()) {
                DB::table('entrenamiento.rutinas')->whereIn('id', $quitar)->delete();
            }
            $this->auditar('entrenamiento', 'ACTUALIZAR', 'entrenamiento.rutinas', $planId,
                (object) ['semana' => $semana, 'dia' => $dia, 'filas' => $actuales->count()],
                (object) ['semana' => $semana, 'dia' => $dia, 'filas' => count($conservar), 'quitadas' => $quitar->all()],
                'Rutina del día guardada desde Armar rutina.');
        });

        return $this->rutinaDelPlan($planId);
    }

    /**
     * Copia un día a otros días, o una semana completa a otras semanas. El destino se
     * reemplaza. Con incremento, la carga en kg o % del RM sube ese porcentaje por cada
     * semana de distancia (semana 1 → 3 con 5 % = +10 %).
     */
    public function copiarRutina(int $planId, int $semanaOrigen, ?string $diaOrigen, array $destinos, float $incremento = 0): array
    {
        $this->obtenerPlan($planId);
        $origen = DB::table('entrenamiento.rutinas')->where('plan_id', $planId)->where('semana', $semanaOrigen)
            ->when($diaOrigen, fn ($q) => $q->where('dia', $diaOrigen))
            ->orderBy('orden')->orderBy('id')->get();
        if ($origen->isEmpty()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['origen' => $diaOrigen ? 'Ese día no tiene ejercicios para copiar.' : 'Esa semana no tiene ejercicios para copiar.']);
        }

        $detalles = $this->detalleSeriesPorRutina($origen->pluck('id')->all());
        $transferencias = $this->transferenciasPorRutina($origen->pluck('id')->all());

        DB::transaction(function () use ($planId, $semanaOrigen, $diaOrigen, $destinos, $incremento, $origen, $detalles, $transferencias): void {
            foreach ($destinos as $destino) {
                $semana = (int) $destino['semana'];
                $porcentaje = $incremento * ($semana - $semanaOrigen);
                $dias = $diaOrigen ? [$destino['dia']] : $origen->pluck('dia')->unique()->values()->all();
                if (! $diaOrigen) {
                    // Copiar la semana deja el destino igual al origen: los días que el origen no tiene se vacían.
                    DB::table('entrenamiento.rutinas')->where('plan_id', $planId)->where('semana', $semana)->whereNotIn('dia', $dias)->delete();
                }
                foreach ($dias as $dia) {
                    $filas = ($diaOrigen ? $origen : $origen->where('dia', $dia))->values()
                        ->map(fn ($r) => array_merge((array) $r, [
                            'id' => null,
                            'transferencias' => $transferencias[$r->id] ?? [],
                            'carga_objetivo' => self::cargaConIncremento($r->tipo_carga, $r->carga_objetivo, $porcentaje),
                            'series_detalle' => isset($detalles[$r->id]) ? array_map(fn (array $s): array => [
                                'repeticiones' => $s['repeticiones'],
                                'carga' => self::cargaConIncremento($r->tipo_carga, $s['carga'], $porcentaje),
                            ], $detalles[$r->id]) : null,
                        ]))
                        ->all();
                    $this->guardarDiaRutina($planId, $semana, $dia, $filas);
                }
            }
        });

        return $this->rutinaDelPlan($planId);
    }

    /** Sube la carga un porcentaje: kg redondeado a 0,5 y % del RM redondeado a 0,5 con tope de 100. RPE y libre no cambian. */
    public static function cargaConIncremento(?string $tipoCarga, mixed $carga, float $porcentaje): ?float
    {
        if ($carga === null || $carga === '' || ! is_numeric($carga)) {
            return null;
        }
        $valor = (float) $carga;
        if ($porcentaje == 0 || ! in_array($tipoCarga, ['KG', 'PORCENTAJE_RM'], true)) {
            return $valor;
        }
        $nuevo = max(0, round($valor * (1 + $porcentaje / 100) * 2) / 2);

        return $tipoCarga === 'PORCENTAJE_RM' ? min(100.0, $nuevo) : $nuevo;
    }

    /**
     * Prescripción por serie (60 % × 7, 70 % × 5, 80 % × 3). Devuelve la fila con su
     * resumen (número de series, repeticiones y carga de la primera) y el detalle, o
     * null si todas las series son iguales: ahí basta la fila.
     *
     * @return array{0: array, 1: ?array}
     */
    public static function resolverSeries(array $fila): array
    {
        $detalle = array_map(fn (array $s): array => [
            'repeticiones' => filled($s['repeticiones'] ?? null) ? trim((string) $s['repeticiones']) : null,
            'carga' => ($fila['tipo_carga'] ?? 'LIBRE') !== 'LIBRE' && is_numeric($s['carga'] ?? null) ? (float) $s['carga'] : null,
        ], array_values($fila['series_detalle'] ?? []));
        unset($fila['series_detalle']);
        if (! $detalle) {
            return [$fila, null];
        }

        $repeticiones = array_column($detalle, 'repeticiones');
        $iguales = count(array_unique(array_map('json_encode', $detalle))) === 1;
        $resumen = count(array_unique($repeticiones)) === 1 ? $repeticiones[0] : implode(', ', array_map(fn ($r) => $r ?? '-', $repeticiones));
        $fila['series'] = count($detalle);
        $fila['repeticiones'] = $resumen === null ? null : mb_strimwidth($resumen, 0, 50, '…');
        $fila['carga_objetivo'] = $detalle[0]['carga'];

        return [$fila, $iguales ? null : $detalle];
    }

    private function insertarDetalleSeries(int $rutinaId, array $datos, array $detalle): void
    {
        $tipo = $datos['tipo_carga'];
        DB::table('entrenamiento.rutina_series')->insert(array_map(fn (array $s, int $i): array => [
            'rutina_id' => $rutinaId, 'numero_serie' => $i + 1, 'tipo_carga' => $tipo, 'repeticiones' => $s['repeticiones'],
            'porcentaje_rm' => $tipo === 'PORCENTAJE_RM' ? $s['carga'] : null,
            'carga_fija' => $tipo === 'KG' ? $s['carga'] : null,
            'rpe' => $tipo === 'RPE' ? $s['carga'] : null,
            'descanso_segundos' => $datos['descanso_segundos'], 'created_at' => now(), 'updated_at' => now(),
        ], $detalle, array_keys($detalle)));
    }

    /** Detalle por serie de cada rutina, solo cuando alguna serie es distinta. */
    private function detalleSeriesPorRutina(array $rutinaIds): array
    {
        return DB::table('entrenamiento.rutina_series')->whereIn('rutina_id', $rutinaIds)->orderBy('numero_serie')->get()
            ->groupBy('rutina_id')
            ->map(fn ($series) => $series->map(function ($s): array {
                $carga = $s->porcentaje_rm ?? $s->carga_fija ?? $s->rpe;

                return ['repeticiones' => $s->repeticiones, 'carga' => $carga !== null ? (float) $carga : null];
            })->values()->all())
            ->filter(fn (array $detalle) => count(array_unique(array_map('json_encode', $detalle))) > 1)
            ->all();
    }

    /** Transferencias de cada fila (sentadilla → 6 saltos al cajón), como las usa «Armar rutina». */
    private function transferenciasPorRutina(array $rutinaIds): array
    {
        return DB::table('entrenamiento.rutina_transferencias as t')
            ->join('entrenamiento.ejercicios as e', 'e.id', '=', 't.ejercicio_id')
            ->leftJoin('entrenamiento.rutina_transferencia_series as s', fn ($j) => $j->on('s.transferencia_id', '=', 't.id')->where('s.numero_serie', 1))
            ->whereIn('t.rutina_id', $rutinaIds)->orderBy('t.orden')
            ->get(['t.rutina_id', 't.ejercicio_id', 'e.nombre', 't.modo_aplicacion', 't.observaciones', 's.repeticiones', 's.tiempo_segundos', 's.distancia_metros'])
            ->groupBy('rutina_id')
            ->map(fn ($lista) => $lista->map(fn (object $t): array => [
                'ejercicio_id' => (int) $t->ejercicio_id, 'nombre' => $t->nombre, 'modo_aplicacion' => $t->modo_aplicacion, 'observaciones' => $t->observaciones,
                'repeticiones' => $t->repeticiones, 'tiempo_segundos' => $t->tiempo_segundos,
                'distancia_metros' => $t->distancia_metros !== null ? (float) $t->distancia_metros : null,
            ])->values()->all())->all();
    }

    /** Reemplaza las transferencias de una fila: una vez por serie principal, o una sola vez al terminar. */
    private function guardarTransferencias(int $rutinaId, int $series, array $transferencias): void
    {
        DB::table('entrenamiento.rutina_transferencias')->where('rutina_id', $rutinaId)->delete();
        foreach (array_values($transferencias) as $i => $t) {
            $modo = $t['modo_aplicacion'] ?? 'DESPUES_DE_SERIE';
            $id = DB::table('entrenamiento.rutina_transferencias')->insertGetId([
                'rutina_id' => $rutinaId, 'ejercicio_id' => (int) $t['ejercicio_id'], 'orden' => $i + 1, 'modo_aplicacion' => $modo,
                'observaciones' => $t['observaciones'] ?? null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('entrenamiento.rutina_transferencia_series')->insert(array_map(fn (int $n): array => [
                'transferencia_id' => $id, 'numero_serie' => $n, 'repeticiones' => $t['repeticiones'] ?? null,
                'tiempo_segundos' => $t['tiempo_segundos'] ?? null, 'distancia_metros' => $t['distancia_metros'] ?? null,
                'created_at' => now(), 'updated_at' => now(),
            ], range(1, $modo === 'DESPUES_DE_SERIE' ? $series : 1)));
        }
    }

    private function datosFilaRutina(array $fila): array
    {
        $tipo = $fila['tipo_carga'] ?? 'LIBRE';

        return [
            'ejercicio_id' => (int) $fila['ejercicio_id'],
            'bloque' => filled($fila['bloque'] ?? null) ? trim($fila['bloque']) : null,
            'series' => max(1, (int) ($fila['series'] ?? 1)),
            'repeticiones' => filled($fila['repeticiones'] ?? null) ? trim((string) $fila['repeticiones']) : null,
            'tipo_carga' => $tipo,
            'carga_objetivo' => $tipo === 'LIBRE' || ! is_numeric($fila['carga_objetivo'] ?? null) ? null : (float) $fila['carga_objetivo'],
            'descanso_segundos' => is_numeric($fila['descanso_segundos'] ?? null) ? (int) $fila['descanso_segundos'] : null,
            'notas' => filled($fila['notas'] ?? null) ? trim($fila['notas']) : null,
        ];
    }

    private function cambioPrescripcion(object $antes, array $datos): bool
    {
        foreach (['ejercicio_id', 'series', 'repeticiones', 'tipo_carga', 'carga_objetivo', 'descanso_segundos'] as $campo) {
            if ((string) ($antes->{$campo} ?? '') !== (string) ($datos[$campo] ?? '') && ! (is_numeric($antes->{$campo}) && is_numeric($datos[$campo]) && (float) $antes->{$campo} === (float) $datos[$campo])) {
                return true;
            }
        }

        return false;
    }

    /** Rutinas modelo (planes sin cliente) con su membresía, sexo y tamaño. */
    public function listarModelos(array $filtros)
    {
        $query = DB::table('entrenamiento.planes as pl')
            ->leftJoin('membresias.planes as mp', 'mp.id', '=', 'pl.membresia_plan_id')
            ->where('pl.es_modelo', true)
            ->select('pl.*', 'mp.nombre as membresia_plan_nombre',
                DB::raw('(SELECT COALESCE(MAX(r.semana), 0) FROM entrenamiento.rutinas r WHERE r.plan_id = pl.id) as semanas'),
                DB::raw('(SELECT COUNT(*) FROM entrenamiento.rutinas r WHERE r.plan_id = pl.id) as ejercicios'),
                DB::raw('(SELECT COUNT(*) FROM entrenamiento.planes c WHERE c.modelo_origen_id = pl.id AND NOT c.es_modelo) as copias'));
        $this->buscar($query, $filtros['busqueda'] ?? null, ['pl.nombre', 'mp.nombre', 'pl.objetivo']);
        $this->filtrarTexto($query, 'pl.nombre', $filtros['nombre'] ?? null);
        $this->filtrarTexto($query, DB::raw("COALESCE(mp.nombre, 'Solo pizarra')"), $filtros['membresia'] ?? null);
        $this->filtrarTexto($query, DB::raw("COALESCE(pl.genero, 'AMBOS')"), $filtros['genero'] ?? null);
        $this->filtrarTexto($query, DB::raw("COALESCE(pl.sistema, 'Sin sistema')"), $filtros['sistema'] ?? null);
        $this->filtrarTexto($query, 'pl.estado', $filtros['estado'] ?? null);

        $hoy = now('America/Guayaquil')->toDateString();

        return $query->orderByRaw('mp.nombre NULLS FIRST')->orderBy('pl.genero')->orderByDesc('pl.id')
            ->paginate($filtros['per_page'] ?? 5, ['*'], 'page', $filtros['page'] ?? 1)
            ->through(function (object $modelo) use ($hoy): object {
                $modelo->semana_en_curso = (int) $modelo->semanas ? self::semanaDelGrupo($modelo->fecha_inicio, (int) $modelo->semanas, $hoy) : null;

                return $modelo;
            });
    }

    public function guardarModelo(array $datos, ?int $id = null): object
    {
        if ($id && ! DB::table('entrenamiento.planes')->where('id', $id)->where('es_modelo', true)->exists()) {
            throw new \Illuminate\Database\Eloquent\ModelNotFoundException('La rutina modelo no existe.');
        }
        $datos = [
            'nombre' => trim($datos['nombre']), 'objetivo' => $datos['objetivo'] ?? null, 'observaciones' => $datos['observaciones'] ?? null,
            'membresia_plan_id' => ! empty($datos['membresia_plan_id']) ? (int) $datos['membresia_plan_id'] : null, 'genero' => $datos['genero'] ?? null ?: null,
            'estado' => $datos['estado'], 'es_modelo' => true, 'cliente_id' => null,
        ] + (array_key_exists('sistema', $datos) ? ['sistema' => $datos['sistema']] : [])
            + (! empty($datos['fecha_inicio']) ? ['fecha_inicio' => $datos['fecha_inicio']] : ($id ? [] : ['fecha_inicio' => now('America/Guayaquil')->toDateString()]));
        if ($datos['estado'] === 'ACTIVO' && $datos['membresia_plan_id']) {
            // Una sola rutina modelo activa por membresía y sexo: es la que ve el cliente en la app.
            $choca = DB::table('entrenamiento.planes')->where('es_modelo', true)->where('estado', 'ACTIVO')
                ->where('membresia_plan_id', $datos['membresia_plan_id'])
                ->when($datos['genero'], fn ($q, $g) => $q->where('genero', $g), fn ($q) => $q->whereNull('genero'))
                ->when($id, fn ($q) => $q->where('id', '<>', $id))->value('nombre');
            if ($choca) {
                throw \Illuminate\Validation\ValidationException::withMessages(['estado' => "Ya hay una rutina modelo activa para esa membresía y sexo: «{$choca}». Pausa esa primero."]);
            }
        }

        return $this->obtenerPlan($this->guardarRetornandoId('entrenamiento.planes', $datos, $id));
    }

    /**
     * Deja en la consulta el plan propio que rige en una fecha: primero la pretemporada y,
     * si no hay, el que empezó más tarde. Única regla para la app y para quien planifica.
     */
    public static function planVigente(\Illuminate\Database\Query\Builder $query, mixed $fecha, string $tabla = 'pl'): \Illuminate\Database\Query\Builder
    {
        return $query->where("$tabla.estado", 'ACTIVO')->where("$tabla.es_modelo", false)
            ->whereDate("$tabla.fecha_inicio", '<=', $fecha)
            ->where(fn ($q) => $q->whereNull("$tabla.fecha_fin")->orWhereDate("$tabla.fecha_fin", '>=', $fecha))
            ->orderByDesc("$tabla.es_pretemporada")->orderByDesc("$tabla.fecha_inicio")->orderByDesc("$tabla.id")->limit(1);
    }

    /**
     * Copia una rutina modelo a un plan propio del cliente para personalizarla.
     * Desde ese momento el cliente ve su plan propio en vez del modelo.
     */
    public function asignarModelo(int $modeloId, int $clienteId, string $fechaInicio, ?int $entrenadorId): object
    {
        $modelo = DB::table('entrenamiento.planes')->where('id', $modeloId)->where('es_modelo', true)->first(['nombre']);
        if (! $modelo) {
            throw new \Illuminate\Database\Eloquent\ModelNotFoundException('La rutina modelo no existe.');
        }

        return $this->copiarPlan($modeloId, ['cliente_id' => $clienteId, 'entrenador_id' => $entrenadorId, 'nombre' => $modelo->nombre, 'fecha_inicio' => $fechaInicio]);
    }

    /** Último día de una rutina si empieza en esa fecha: cada semana son 7 días. */
    public function finDeRutina(int $planId, string $inicio): string
    {
        $semanas = max(1, (int) DB::table('entrenamiento.rutinas')->where('plan_id', $planId)->max('semana'));

        return \Illuminate\Support\Carbon::parse($inicio)->addWeeks($semanas)->subDay()->toDateString();
    }

    /**
     * Crea un plan con todos los ejercicios, series y transferencias de otro. Por defecto es
     * un plan propio activo; $datos lo completa o lo cambia (cliente, nombre, fechas, modelo…).
     */
    public function copiarPlan(int $origenId, array $datos): object
    {
        $origen = DB::table('entrenamiento.planes')->where('id', $origenId)->first();
        abort_unless($origen, 404, 'La rutina no existe.');
        // El objetivo y las observaciones de un plan personal hablan de esa persona: no pasan a otra ni a la pizarra.
        $textos = $origen->es_modelo || (int) $origen->cliente_id === (int) ($datos['cliente_id'] ?? 0);

        return DB::transaction(function () use ($origen, $datos, $textos): object {
            $datos['nombre'] = mb_substr($datos['nombre'], 0, 150);
            $planId = $this->guardarRetornandoId('entrenamiento.planes', $datos + [
                'sistema' => $origen->sistema, 'objetivo' => $textos ? $origen->objetivo : null, 'observaciones' => $textos ? $origen->observaciones : null,
                'fecha_fin' => $this->finDeRutina((int) $origen->id, $datos['fecha_inicio']),
                'estado' => 'ACTIVO', 'es_modelo' => false, 'modelo_origen_id' => $origen->id,
            ], null);
            $filas = DB::table('entrenamiento.rutinas')->where('plan_id', $origen->id)->orderBy('semana')->orderBy('dia')->orderBy('orden')->get();
            $detalles = $this->detalleSeriesPorRutina($filas->pluck('id')->all());
            $transferencias = $this->transferenciasPorRutina($filas->pluck('id')->all());
            foreach ($filas as $fila) {
                $datos = array_merge((array) $fila, ['plan_id' => $planId, 'created_at' => now(), 'updated_at' => now()]);
                unset($datos['id']);
                $rutinaId = DB::table('entrenamiento.rutinas')->insertGetId($datos);
                if (isset($detalles[$fila->id])) {
                    $this->insertarDetalleSeries($rutinaId, $datos, $detalles[$fila->id]);
                }
                $this->guardarTransferencias($rutinaId, (int) $fila->series, $transferencias[$fila->id] ?? []);
            }

            return $this->obtenerPlan($planId);
        });
    }

    /**
     * Rutina modelo que le toca a un cliente sin plan propio: la activa de la membresía
     * vigente hoy y de su sexo (si no hay una para su sexo, la de «ambos»). La semana es
     * la misma para todo el grupo y para la pizarra, sin importar cuándo se inscribió.
     */
    public function modeloParaCliente(int $clienteId): ?object
    {
        $hoy = now('America/Guayaquil')->toDateString();
        $membresia = DB::table('membresias.membresias as m')
            ->join('membresias.planes as p', 'p.id', '=', 'm.plan_id')
            ->where('m.deportista_id', $clienteId)->where('m.estado', 'ACTIVA')
            ->whereDate('m.fecha_inicio', '<=', $hoy)->whereDate('m.fecha_fin', '>=', $hoy)
            ->orderByRaw("CASE WHEN p.tipo_producto = 'MEMBRESIA' THEN 0 ELSE 1 END")->orderByDesc('m.fecha_inicio')
            ->first(['m.plan_id']);
        if (! $membresia) {
            return null;
        }
        $genero = DB::table('clientes.deportistas as d')->leftJoin('personas.personas as p', 'p.id', '=', 'd.persona_id')
            ->where('d.id', $clienteId)->value(DB::raw('COALESCE(p.genero, d.genero)'));
        $genero = in_array($genero, ['FEMENINO', 'MASCULINO'], true) ? $genero : null;

        $modelo = DB::table('entrenamiento.planes')->where('es_modelo', true)->where('estado', 'ACTIVO')
            ->where('membresia_plan_id', $membresia->plan_id)
            ->where(fn ($q) => $q->whereNull('genero')->when($genero, fn ($q2) => $q2->orWhere('genero', $genero)))
            ->orderByRaw('CASE WHEN genero IS NULL THEN 1 ELSE 0 END')->orderByDesc('id')
            ->first(['id', 'nombre', 'objetivo', 'fecha_inicio', 'fecha_fin']);
        if (! $modelo) {
            return null;
        }
        $semanas = (int) DB::table('entrenamiento.rutinas')->where('plan_id', $modelo->id)->max('semana');
        if ($semanas < 1) {
            return null;
        }
        $modelo->total_semanas = $semanas;
        $modelo->semana_en_curso = self::semanaDelGrupo($modelo->fecha_inicio, $semanas, $hoy);
        $modelo->es_modelo = true;

        return $modelo;
    }

    /**
     * Semana en que va un grupo: cambia cada lunes desde la semana en que empezó la rutina
     * y vuelve a la 1 al terminar. Antes de empezar se muestra la primera.
     */
    public static function semanaDelGrupo(string $inicio, int $semanas, string $hoy): int
    {
        $lunes = fn (string $fecha) => \Illuminate\Support\Carbon::parse($fecha)->startOfWeek(\Illuminate\Support\Carbon::MONDAY);
        $transcurridas = intdiv((int) round($lunes($inicio)->diffInDays($lunes($hoy))), 7);

        return $transcurridas < 1 ? 1 : ($transcurridas % max(1, $semanas)) + 1;
    }

    /** Semana de un plan propio: corre de 7 en 7 días desde su fecha de inicio. */
    public static function semanaDelPlan(string $inicio, string $hoy): int
    {
        return max(1, intdiv((int) \Illuminate\Support\Carbon::parse($inicio)->startOfDay()->diffInDays(\Illuminate\Support\Carbon::parse($hoy)->startOfDay()), 7) + 1);
    }

    /** Planes cuyas rutinas puede ver y registrar el cliente en la app: los suyos, el modelo que le toca y los de la pizarra. */
    public function planesVisiblesDelCliente(int $clienteId): array
    {
        $propios = DB::table('entrenamiento.planes')->where('cliente_id', $clienteId)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $modelo = $this->modeloParaCliente($clienteId);

        $pizarra = app(PizarraPublicadaServicio::class)->paraDeportista($clienteId)->pluck('id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique([...$propios, ...($modelo ? [(int) $modelo->id] : []), ...$pizarra]));
    }

    public function listarRutinas(array $filtros, ?\Closure $limitar = null)
    {
        $query = DB::table('entrenamiento.rutinas')
            ->join('entrenamiento.planes', 'entrenamiento.rutinas.plan_id', '=', 'entrenamiento.planes.id')
            ->join('entrenamiento.ejercicios', 'entrenamiento.rutinas.ejercicio_id', '=', 'entrenamiento.ejercicios.id')
            ->join('clientes.deportistas', 'entrenamiento.planes.cliente_id', '=', 'clientes.deportistas.id')
            ->leftJoin('seguridad.users as clientes', 'clientes.deportistas.usuario_id', '=', 'clientes.id')
            ->leftJoin('personas.personas as pcli', 'pcli.id', '=', 'clientes.deportistas.persona_id')
            ->select('entrenamiento.rutinas.*', 'entrenamiento.planes.nombre as plan_nombre', DB::raw("COALESCE(pcli.nombre_completo, clientes.name, clientes.deportistas.codigo_deportista) as cliente_nombre"), 'entrenamiento.ejercicios.nombre as ejercicio_nombre');

        $query->where('entrenamiento.planes.es_modelo', false);
        $limitar && $limitar($query, 'entrenamiento.planes.cliente_id');
        if (! empty($filtros['cliente_id'])) {
            $query->where('entrenamiento.planes.cliente_id', $filtros['cliente_id']);
        }
        if (! empty($filtros['plan_id'])) {
            $query->where('entrenamiento.rutinas.plan_id', $filtros['plan_id']);
        }

        $this->buscar($query, $filtros['busqueda'] ?? null, ['entrenamiento.planes.nombre', 'COALESCE(pcli.nombre_completo, clientes.name, clientes.deportistas.codigo_deportista)', 'entrenamiento.ejercicios.nombre', 'entrenamiento.rutinas.dia', 'entrenamiento.rutinas.bloque']);
        $this->filtrarTexto($query, 'entrenamiento.planes.nombre', $filtros['plan'] ?? null);
        $this->filtrarTexto($query, 'entrenamiento.ejercicios.nombre', $filtros['ejercicio'] ?? null);
        $this->filtrarTexto($query, 'entrenamiento.rutinas.dia', $filtros['dia'] ?? null);

        return $query->orderBy('entrenamiento.rutinas.semana')->orderBy('entrenamiento.rutinas.dia')->orderBy('entrenamiento.rutinas.orden')
            ->paginate($filtros['per_page'] ?? 5, ['*'], 'page', $filtros['page'] ?? 1);
    }

    public function guardarRutina(array $datos, ?int $id = null): object
    {
        return $this->obtenerRutina($this->guardarRetornandoId('entrenamiento.rutinas', $datos, $id));
    }

    public function listarRm(array $filtros)
    {
        $query = DB::table('entrenamiento.rm_registros')
            ->join('clientes.deportistas', 'entrenamiento.rm_registros.cliente_id', '=', 'clientes.deportistas.id')
            ->leftJoin('seguridad.users as clientes', 'clientes.deportistas.usuario_id', '=', 'clientes.id')
            ->leftJoin('personas.personas as pcli', 'pcli.id', '=', 'clientes.deportistas.persona_id')
            ->join('entrenamiento.ejercicios', 'entrenamiento.rm_registros.ejercicio_id', '=', 'entrenamiento.ejercicios.id')
            ->select('entrenamiento.rm_registros.*', DB::raw("COALESCE(pcli.nombre_completo, clientes.name, clientes.deportistas.codigo_deportista) as cliente_nombre"), 'clientes.deportistas.codigo_deportista', 'entrenamiento.ejercicios.nombre as ejercicio_nombre');

        if (! empty($filtros['cliente_id'])) {
            $query->where('entrenamiento.rm_registros.cliente_id', $filtros['cliente_id']);
        }

        $this->buscar($query, $filtros['busqueda'] ?? null, ['COALESCE(pcli.nombre_completo, clientes.name, clientes.deportistas.codigo_deportista)', 'clientes.deportistas.codigo_deportista', 'entrenamiento.ejercicios.nombre', 'entrenamiento.rm_registros.tipo_registro']);
        $this->filtrarTexto($query, DB::raw('COALESCE(pcli.nombre_completo, clientes.name, clientes.deportistas.codigo_deportista)'), $filtros['cliente'] ?? null);
        $this->filtrarTexto($query, 'entrenamiento.ejercicios.nombre', $filtros['ejercicio'] ?? null);
        $this->filtrarTexto($query, 'entrenamiento.rm_registros.tipo_registro', $filtros['tipo'] ?? null);

        return $query->orderByDesc('entrenamiento.rm_registros.fecha_registro')->paginate($filtros['per_page'] ?? 5, ['*'], 'page', $filtros['page'] ?? 1);
    }

    public function guardarRm(array $datos, ?int $id = null): object
    {
        $this->validarEjercicioConRm((int) $datos['ejercicio_id'], $id);

        return $this->obtenerRm($this->guardarRetornandoId('entrenamiento.rm_registros', self::calcularRm($datos), $id));
    }

    /**
     * RM según cómo se tomó: INICIAL lo pone el entrenador a ojo, DIRECTO es una repetición
     * máxima y ESTIMADO sale de una serie de 1 a 10 repeticiones (fórmula de Epley).
     */
    public static function calcularRm(array $datos): array
    {
        $repeticiones = $datos['repeticiones'] ?? null;
        $peso = (float) $datos['peso'];
        if ($datos['tipo_registro'] === 'ESTIMADO') {
            if (empty($repeticiones)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['repeticiones' => 'Indica de 1 a 10 repeticiones para estimar la RM.']);
            }

            return ['rm_estimado' => round($peso * (1 + $repeticiones / 30), 2)] + $datos;
        }
        if ($datos['tipo_registro'] === 'DIRECTO' && $repeticiones !== null && (int) $repeticiones !== 1) {
            throw \Illuminate\Validation\ValidationException::withMessages(['repeticiones' => 'La 1RM directa requiere una repetición.']);
        }

        return ['repeticiones' => $datos['tipo_registro'] === 'DIRECTO' ? 1 : null, 'rm_estimado' => $peso] + $datos;
    }

    /** Solo se toma RM a los ejercicios marcados por el entrenador; un registro anterior puede corregirse sin cambiar de ejercicio. */
    private function validarEjercicioConRm(int $ejercicioId, ?int $registroId): void
    {
        if (DB::table('entrenamiento.ejercicios')->where('id', $ejercicioId)->value('mide_rm')) {
            return;
        }
        $mismoEjercicio = $registroId && DB::table('entrenamiento.rm_registros')->where('id', $registroId)->where('ejercicio_id', $ejercicioId)->exists();
        if (! $mismoEjercicio) {
            throw \Illuminate\Validation\ValidationException::withMessages(['ejercicio_id' => 'A este ejercicio no se le toma RM. Márcalo primero en el catálogo de Ejercicios.']);
        }
    }

    /**
     * Último RM registrado del cliente, por ejercicio. Se usa para calcular
     * el peso sugerido cuando una rutina tiene tipo_carga = PORCENTAJE_RM
     * (peso sugerido = carga_objetivo% x último rm_estimado de ese ejercicio).
     */
    public function ultimosRmPorCliente(int $clienteId): array
    {
        $ultimos = $this->ultimosRmPorEjercicio($clienteId);
        $nombres = DB::table('entrenamiento.ejercicios')->whereIn('id', $ultimos->keys())->pluck('nombre', 'id');

        return $ultimos->each(fn (object $rm) => $rm->ejercicio_nombre = $nombres->get($rm->ejercicio_id))->toArray();
    }

    public function listarProgreso(array $filtros)
    {
        $query = DB::table('entrenamiento.progresos_corporales')
            ->join('clientes.deportistas', 'entrenamiento.progresos_corporales.cliente_id', '=', 'clientes.deportistas.id')
            ->leftJoin('seguridad.users as clientes', 'clientes.deportistas.usuario_id', '=', 'clientes.id')
            ->leftJoin('personas.personas as pcli', 'pcli.id', '=', 'clientes.deportistas.persona_id')
            ->select('entrenamiento.progresos_corporales.*', DB::raw("COALESCE(pcli.nombre_completo, clientes.name, clientes.deportistas.codigo_deportista) as cliente_nombre"), 'clientes.deportistas.codigo_deportista');

        if (! empty($filtros['cliente_id'])) {
            $query->where('entrenamiento.progresos_corporales.cliente_id', $filtros['cliente_id']);
        }

        $this->buscar($query, $filtros['busqueda'] ?? null, ['COALESCE(pcli.nombre_completo, clientes.name, clientes.deportistas.codigo_deportista)', 'clientes.deportistas.codigo_deportista']);
        $this->filtrarTexto($query, DB::raw('COALESCE(pcli.nombre_completo, clientes.name, clientes.deportistas.codigo_deportista)'), $filtros['cliente'] ?? null);

        return $query->orderByDesc('entrenamiento.progresos_corporales.fecha_registro')->paginate($filtros['per_page'] ?? 5, ['*'], 'page', $filtros['page'] ?? 1);
    }

    public function guardarProgreso(array $datos, ?int $id = null): object
    {
        $datos = $this->conMetricasCorporales($datos);

        return $this->obtenerProgreso($this->guardarRetornandoId('entrenamiento.progresos_corporales', $datos, $id));
    }

    public function obtenerProgreso(int $id): object
    {
        return DB::table('entrenamiento.progresos_corporales')
            ->join('clientes.deportistas', 'entrenamiento.progresos_corporales.cliente_id', '=', 'clientes.deportistas.id')
            ->leftJoin('seguridad.users as clientes', 'clientes.deportistas.usuario_id', '=', 'clientes.id')
            ->leftJoin('personas.personas as pcli', 'pcli.id', '=', 'clientes.deportistas.persona_id')
            ->select('entrenamiento.progresos_corporales.*', DB::raw("COALESCE(pcli.nombre_completo, clientes.name, clientes.deportistas.codigo_deportista) as cliente_nombre"), 'clientes.deportistas.codigo_deportista')
            ->where('entrenamiento.progresos_corporales.id', $id)->first();
    }

    /**
     * Calcula IMC y masa magra en el servidor (nunca se confía en un valor
     * enviado desde el frontend). Fórmulas estándar: IMC = peso / talla_m²,
     * masa magra = peso x (1 - %grasa / 100).
     */
    private function conMetricasCorporales(array $datos): array
    {
        $peso = isset($datos['peso_kg']) ? (float) $datos['peso_kg'] : null;
        $talla = isset($datos['talla_cm']) ? (float) $datos['talla_cm'] : null;
        $grasa = isset($datos['grasa_corporal_pct']) ? (float) $datos['grasa_corporal_pct'] : null;

        $datos['imc'] = ($peso && $talla && $talla > 0)
            ? round($peso / (($talla / 100) ** 2), 2)
            : null;

        $datos['masa_magra_kg'] = ($peso && $grasa !== null && $grasa >= 0 && $grasa <= 100)
            ? round($peso * (1 - ($grasa / 100)), 2)
            : null;

        return $datos;
    }

    public function catalogos(?\Closure $limitar = null): array
    {
        return [
            'clientes' => DB::table('clientes.deportistas')->leftJoin('seguridad.users', 'clientes.deportistas.usuario_id', '=', 'seguridad.users.id')->leftJoin('personas.personas as pcli', 'pcli.id', '=', 'clientes.deportistas.persona_id')->orderByRaw('COALESCE(pcli.nombre_completo, seguridad.users.name)')->get(['clientes.deportistas.id', 'clientes.deportistas.codigo_deportista', DB::raw('COALESCE(pcli.nombre_completo, seguridad.users.name, clientes.deportistas.codigo_deportista) as nombre')]),
            'entrenadores' => DB::table('entrenamiento.entrenadores')->join('seguridad.users', 'entrenamiento.entrenadores.usuario_id', '=', 'seguridad.users.id')->orderBy('seguridad.users.name')->get(['seguridad.users.id', 'seguridad.users.name as nombre']),
            'ejercicios' => DB::table('entrenamiento.ejercicios')->where('activo', true)->orderBy('nombre')->get(['id', 'nombre', 'grupo_muscular', 'mide_rm']),
            'planes' => $this->planesQueVe($limitar)->orderByDesc('created_at')->get(['id', 'nombre', 'cliente_id', 'estado']),
            'sistemas' => config('entrenamiento.sistemas'),
            'listas_ejercicio' => [
                'grupos' => config('entrenamiento.grupos_musculares'),
                'equipamientos' => config('entrenamiento.equipamientos'),
                'tipos' => config('entrenamiento.tipos_entrenamiento'),
            ],
            'subir_videos' => (bool) config('entrenamiento.subir_videos'),
        ];
    }

    public function opcionesFiltro(?\Closure $limitar = null): array
    {
        return [
            'nombre' => DB::table('entrenamiento.ejercicios')->distinct()->orderBy('nombre')->pluck('nombre')->values(),
            'grupo' => DB::table('entrenamiento.ejercicios')->distinct()->orderBy('grupo_muscular')->pluck('grupo_muscular')->values(),
            'equipamiento' => DB::table('entrenamiento.ejercicios')->distinct()->orderBy('equipamiento')->pluck('equipamiento')->values(),
            'tipo' => DB::table('entrenamiento.ejercicios')->selectRaw("DISTINCT COALESCE(tipo_entrenamiento, 'Sin tipo') as tipo")->orderBy('tipo')->pluck('tipo')->values(),
            'cliente' => DB::table('clientes.deportistas')->leftJoin('seguridad.users', 'clientes.deportistas.usuario_id', '=', 'seguridad.users.id')->leftJoin('personas.personas as pcli', 'pcli.id', '=', 'clientes.deportistas.persona_id')->selectRaw('DISTINCT COALESCE(pcli.nombre_completo, seguridad.users.name, clientes.deportistas.codigo_deportista) as nombre')->orderBy('nombre')->pluck('nombre')->values(),
            'entrenador' => DB::table('entrenamiento.entrenadores')->join('seguridad.users', 'entrenamiento.entrenadores.usuario_id', '=', 'seguridad.users.id')->distinct()->orderBy('seguridad.users.name')->pluck('seguridad.users.name')->values(),
            'plan' => $this->planesQueVe($limitar)->distinct()->orderBy('nombre')->pluck('nombre')->values(),
            'ejercicio' => DB::table('entrenamiento.ejercicios')->distinct()->orderBy('nombre')->pluck('nombre')->values(),
        ];
    }

    /** Las rutinas modelo son de todos; un plan propio, solo de quien lo entrena o planifica. */
    private function planesQueVe(?\Closure $limitar): \Illuminate\Database\Query\Builder
    {
        return DB::table('entrenamiento.planes')->when($limitar !== null, fn ($q) => $q->where(
            fn ($q2) => $q2->where('es_modelo', true)->orWhere(function ($q3) use ($limitar): void { $limitar($q3->whereNotNull('cliente_id'), 'cliente_id'); })
        ));
    }

    private function guardar(string $tabla, array $datos, ?int $id): object
    {
        $id = $this->guardarRetornandoId($tabla, $datos, $id);

        return DB::table($tabla)->where('id', $id)->first();
    }

    private function guardarRetornandoId(string $tabla, array $datos, ?int $id): int
    {
        $antes = $id ? DB::table($tabla)->where('id', $id)->first() : null;
        $datos['updated_at'] = now();
        if ($id) {
            DB::table($tabla)->where('id', $id)->update($datos);
            $this->auditar('entrenamiento', 'ACTUALIZAR', $tabla, $id, $antes, DB::table($tabla)->where('id', $id)->first());

            return $id;
        }

        $datos['created_at'] = now();
        $nuevoId = DB::table($tabla)->insertGetId($datos);
        $this->auditar('entrenamiento', 'CREAR', $tabla, $nuevoId, null, DB::table($tabla)->where('id', $nuevoId)->first());

        return $nuevoId;
    }

    private function obtenerPlan(int $id): object
    {
        $plan = DB::table('entrenamiento.planes')
            ->leftJoin('clientes.deportistas', 'entrenamiento.planes.cliente_id', '=', 'clientes.deportistas.id')
            ->leftJoin('membresias.planes as mp', 'mp.id', '=', 'entrenamiento.planes.membresia_plan_id')
            ->leftJoin('seguridad.users as clientes', 'clientes.deportistas.usuario_id', '=', 'clientes.id')
            ->leftJoin('personas.personas as pcli', 'pcli.id', '=', 'clientes.deportistas.persona_id')
            ->leftJoin('seguridad.users as entrenadores', 'entrenamiento.planes.entrenador_id', '=', 'entrenadores.id')
            ->select('entrenamiento.planes.*', DB::raw("COALESCE(pcli.nombre_completo, clientes.name, clientes.deportistas.codigo_deportista) as cliente_nombre"), 'clientes.deportistas.codigo_deportista', 'entrenadores.name as entrenador_nombre', 'mp.nombre as membresia_plan_nombre')
            ->where('entrenamiento.planes.id', $id)->first();
        if (! $plan) {
            throw new \Illuminate\Database\Eloquent\ModelNotFoundException('El plan de entrenamiento no existe.');
        }

        return $plan;
    }

    private function obtenerRutina(int $id): object
    {
        return DB::table('entrenamiento.rutinas')
            ->join('entrenamiento.planes', 'entrenamiento.rutinas.plan_id', '=', 'entrenamiento.planes.id')
            ->join('entrenamiento.ejercicios', 'entrenamiento.rutinas.ejercicio_id', '=', 'entrenamiento.ejercicios.id')
            ->join('clientes.deportistas', 'entrenamiento.planes.cliente_id', '=', 'clientes.deportistas.id')
            ->leftJoin('seguridad.users as clientes', 'clientes.deportistas.usuario_id', '=', 'clientes.id')
            ->leftJoin('personas.personas as pcli', 'pcli.id', '=', 'clientes.deportistas.persona_id')
            ->select('entrenamiento.rutinas.*', 'entrenamiento.planes.nombre as plan_nombre', DB::raw("COALESCE(pcli.nombre_completo, clientes.name, clientes.deportistas.codigo_deportista) as cliente_nombre"), 'entrenamiento.ejercicios.nombre as ejercicio_nombre')
            ->where('entrenamiento.rutinas.id', $id)->first();
    }

    private function obtenerRm(int $id): object
    {
        return DB::table('entrenamiento.rm_registros')
            ->join('clientes.deportistas', 'entrenamiento.rm_registros.cliente_id', '=', 'clientes.deportistas.id')
            ->leftJoin('seguridad.users as clientes', 'clientes.deportistas.usuario_id', '=', 'clientes.id')
            ->leftJoin('personas.personas as pcli', 'pcli.id', '=', 'clientes.deportistas.persona_id')
            ->join('entrenamiento.ejercicios', 'entrenamiento.rm_registros.ejercicio_id', '=', 'entrenamiento.ejercicios.id')
            ->select('entrenamiento.rm_registros.*', DB::raw("COALESCE(pcli.nombre_completo, clientes.name, clientes.deportistas.codigo_deportista) as cliente_nombre"), 'clientes.deportistas.codigo_deportista', 'entrenamiento.ejercicios.nombre as ejercicio_nombre')
            ->where('entrenamiento.rm_registros.id', $id)->first();
    }

    private function buscar($query, ?string $busqueda, array $columnas): void
    {
        if (empty($busqueda)) {
            return;
        }

        $texto = mb_strtolower($busqueda);
        $query->where(function ($q) use ($columnas, $texto): void {
            foreach ($columnas as $columna) {
                $q->orWhereRaw("LOWER({$columna}) LIKE ?", ["%{$texto}%"]);
            }
        });
    }

    private function filtrarTexto($query, \Illuminate\Contracts\Database\Query\Expression|string $columna, mixed $valor): void
    {
        if (empty($valor)) {
            return;
        }

        $valores = is_array($valor) ? array_filter($valor) : [$valor];
        $sql = $columna instanceof \Illuminate\Contracts\Database\Query\Expression ? $columna->getValue(DB::getQueryGrammar()) : $columna;
        is_array($valor)
            ? $query->whereIn($columna, $valores)
            : $query->whereRaw("LOWER({$sql}) LIKE ?", ['%'.mb_strtolower($valor).'%']);
    }

    private function filtrarBooleano($query, string $columna, mixed $valor): void
    {
        if ($valor === null || $valor === '') {
            return;
        }

        $booleanos = collect(is_array($valor) ? $valor : [$valor])
            ->map(fn ($item) => filter_var($item, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE))
            ->filter(fn ($item) => $item !== null)
            ->values();

        if ($booleanos->isNotEmpty()) {
            $query->whereIn($columna, $booleanos->all());
        }
    }

    /** Factor de conversión de kilos a libras. */
    public const KG_A_LB = 2.2046226218;

    /**
     * Último RM del cliente por ejercicio: el de fecha más reciente y, si hay
     * empate, el último registrado. El que pone el propio deportista solo vale
     * mientras el entrenador no haya registrado uno. Lo usan la pizarra (web) y Mi rutina (app).
     */
    public function ultimosRmPorEjercicio(int $clienteId): \Illuminate\Support\Collection
    {
        return DB::table('entrenamiento.rm_registros')
            ->where('cliente_id', $clienteId)
            ->orderBy('ejercicio_id')->orderByRaw("CASE WHEN tipo_registro = 'DEPORTISTA' THEN 1 ELSE 0 END")
            ->orderByDesc('fecha_registro')->orderByDesc('id')
            ->get(['ejercicio_id', 'tipo_registro', 'peso', 'rm_estimado', 'fecha_registro'])
            ->unique('ejercicio_id')
            ->keyBy('ejercicio_id');
    }

    /** Carga en kg de una serie: % del RM si la serie es por porcentaje, o la carga fija. */
    public function cargaSerie(object $serie, ?float $rm): ?float
    {
        if ($serie->tipo_carga === 'PORCENTAJE_RM' && $rm && $serie->porcentaje_rm !== null) {
            return round(($rm * (float) $serie->porcentaje_rm) / 100, 2);
        }

        return $serie->carga_fija !== null ? (float) $serie->carga_fija : null;
    }

    public static function esConBarra(?string $equipamiento): bool
    {
        return str_contains(mb_strtolower((string) $equipamiento), 'barra');
    }

    /**
     * Carga que se puede armar de verdad. Con barra va en saltos de 2,5 kg (1,25 por lado) y,
     * si sale de un % del RM, nunca baja de los 20 kg de la barra vacía.
     */
    public static function cargaArmable(?float $kg, bool $conBarra, ?string $tipoCarga): ?float
    {
        if ($kg === null || ! $conBarra) {
            return $kg;
        }
        $armable = round($kg / 2.5) * 2.5;

        return $tipoCarga === 'PORCENTAJE_RM' ? max(self::BARRA_KG, $armable) : $armable;
    }

    /**
     * Series de una rutina. Si el entrenador no detalló cada serie (la web
     * carga la rutina con series, repeticiones y carga), se arman a partir de
     * la rutina para que la pizarra, Mi rutina y el RM temporal muestren lo mismo.
     */
    public function filasSeries(object $rutina): \Illuminate\Support\Collection
    {
        $filas = DB::table('entrenamiento.rutina_series')->where('rutina_id', $rutina->id)->orderBy('numero_serie')->get();
        if ($filas->isNotEmpty()) {
            return $filas;
        }

        $porcentaje = $rutina->tipo_carga === 'PORCENTAJE_RM';

        return collect(range(1, max(1, (int) $rutina->series)))->map(fn (int $n): object => (object) [
            'numero_serie' => $n,
            'tipo_carga' => $rutina->tipo_carga,
            'porcentaje_rm' => $porcentaje ? $rutina->carga_objetivo : null,
            'repeticiones' => $rutina->repeticiones,
            'descanso_segundos' => $rutina->descanso_segundos,
            'rpe' => $rutina->tipo_carga === 'RPE' && is_numeric($rutina->carga_objetivo) ? $rutina->carga_objetivo : null,
            'carga_fija' => ! $porcentaje && $rutina->tipo_carga !== 'RPE' && is_numeric($rutina->carga_objetivo) ? $rutina->carga_objetivo : null,
        ]);
    }

    /** Series en el formato de la app (Mi rutina y RM temporal), con la carga en kg/lb y los discos por lado. */
    public function seriesParaApp(object $rutina, ?float $rm, ?string $origen): array
    {
        $equipamiento = $rutina->equipamiento ?? DB::table('entrenamiento.ejercicios')->where('id', $rutina->ejercicio_id)->value('equipamiento');
        $conBarra = self::esConBarra($equipamiento);

        return $this->filasSeries($rutina)->map(function (object $serie) use ($rm, $origen, $conBarra): array {
            $kg = $this->cargaSerie($serie, $rm);
            $cargable = self::cargaArmable($kg, $conBarra, $serie->tipo_carga);
            $lb = $cargable !== null ? round($cargable * self::KG_A_LB, 2) : null;
            $porcentaje = $serie->porcentaje_rm !== null ? (float) $serie->porcentaje_rm : null;

            return [
                'numero_serie' => (int) $serie->numero_serie,
                'tipo_carga' => $serie->tipo_carga,
                'porcentaje_rm' => $porcentaje,
                'reps' => $serie->repeticiones,
                'descanso_segundos' => $serie->descanso_segundos,
                'rpe' => $serie->rpe !== null ? (float) $serie->rpe : null,
                'carga_kg' => $kg,
                'carga_lb' => $kg !== null ? round($kg * self::KG_A_LB, 2) : null,
                'target_load' => $cargable,
                'prescripcion_carga' => [
                    'carga_exacta' => $kg,
                    'carga_redondeada' => $cargable,
                    'carga_libras' => $lb,
                    'rm_usado' => $rm,
                    'rm_origen' => $rm !== null ? $origen : null,
                ] + ($conBarra ? $this->armadoBarra($cargable) : ['barra_kg' => null, 'discos_por_lado' => [], 'discos_por_lado_lb' => [], 'carga_con_discos_lb' => null]),
            ];
        })->values()->all();
    }

    /**
     * Barra olímpica de 20 kg y discos por lado (de mayor a menor) para llegar a la carga.
     * En el gimnasio hay discos en kg y en libras: con los de libras se arma lo más cercano.
     */
    public function armadoBarra(?float $kg, float $barra = self::BARRA_KG): array
    {
        $porLado = $kg !== null ? max(0, ($kg - $barra) / 2) : 0;
        $porLadoLb = round($porLado * self::KG_A_LB / 2.5) * 2.5;

        return [
            'barra_kg' => $barra,
            'discos_por_lado' => self::discos($porLado, [25, 20, 15, 10, 5, 2.5, 1.25]),
            'discos_por_lado_lb' => self::discos($porLadoLb, [45, 35, 25, 10, 5, 2.5]),
            'carga_con_discos_lb' => $kg !== null ? round($barra + 2 * $porLadoLb / self::KG_A_LB, 1) : null,
        ];
    }

    /** Discos de un lado, de mayor a menor, para sumar un peso. */
    private static function discos(float $peso, array $denominaciones): array
    {
        $discos = [];
        foreach ($denominaciones as $disco) {
            $cantidad = (int) floor(($peso + 0.0001) / $disco);
            if ($cantidad > 0) {
                $discos[] = ['peso' => $disco, 'cantidad' => $cantidad];
                $peso -= $cantidad * $disco;
            }
        }

        return $discos;
    }

    /** Marcas actuales (último RM por ejercicio, misma regla que la pizarra), más reciente primero. */
    public function marcasActuales(int $clienteId): \Illuminate\Support\Collection
    {
        $ultimos = $this->ultimosRmPorEjercicio($clienteId);
        $nombres = DB::table('entrenamiento.ejercicios')->whereIn('id', $ultimos->keys())->pluck('nombre', 'id');

        return $ultimos->map(fn (object $rm, $ejercicioId): object => (object) [
            'ejercicio' => $nombres->get($ejercicioId),
            'rm_estimado' => $rm->rm_estimado,
            'fecha_registro' => $rm->fecha_registro,
        ])->sortByDesc('fecha_registro')->values();
    }

    /** Sesiones de entrenamiento de hoy en adelante que siguen pendientes. */
    public function sesionesProgramadas(int $clienteId): \Illuminate\Support\Collection
    {
        return DB::table('entrenamiento.sesiones as se')
            ->where('se.cliente_id', $clienteId)
            ->whereDate('se.fecha_programada', '>=', now('America/Guayaquil')->toDateString())
            ->whereNotIn('se.estado', ['COMPLETADA', 'CANCELADA'])
            ->orderBy('se.fecha_programada')
            ->get(['se.id', 'se.fecha_programada as fecha', 'se.nombre as titulo', 'se.dia', 'se.semana', 'se.estado']);
    }

    /** Cumplimiento: sesiones completadas sobre el total asignado. */
    public function cumplimientoSesiones(int $clienteId): array
    {
        $total = DB::table('entrenamiento.sesiones')->where('cliente_id', $clienteId)->count();
        $completadas = DB::table('entrenamiento.sesiones')->where('cliente_id', $clienteId)->where('estado', 'COMPLETADA')->count();

        return ['sesiones_completadas' => $completadas, 'sesiones_total' => $total, 'cumplimiento' => $total ? round($completadas / $total * 100) : 0];
    }
}
