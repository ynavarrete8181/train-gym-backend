<?php

namespace App\Http\Controllers\Api\Membresias\Web;

use App\Http\Controllers\Controller;
use App\Services\Membresias\MembresiaServicio;
use App\Services\Ventas\VentaServicio;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MembresiaControlador extends Controller
{
    use \App\Services\Concerns\RegistraAuditoria;

    public function __construct(
        protected MembresiaServicio $membresiaServicio,
        protected \App\Services\Membresias\ContratoCuotasServicio $contratoCuotas,
        protected \App\Services\Membresias\RenovacionContratoProgramadoServicio $renovacionProgramada,
        protected \App\Services\Membresias\HistorialIntegralMembresiaServicio $historialIntegral,
        protected \App\Services\Membresias\ExpedienteMembresiaServicio $expedienteServicio,
        protected \App\Services\Seguridad\AlcanceOperativoService $alcanceOperativo,
        protected VentaServicio $ventaServicio,
        protected \App\Services\Membresias\DescuentoDeportistaServicio $descuentos,
    ) {
    }

    public function index(Request $request)
    {
        $porPagina = $request->input('per_page', 5);
        $pagina = $request->input('page', 1);
        $busqueda = $request->input('busqueda');
        $codigo = $request->input('codigo');
        $cliente = $request->input('cliente');
        $plan = $request->input('plan');
        $estado = $request->input('estado');

        $consulta = DB::table('membresias.membresias')
            ->join('clientes.deportistas', 'membresias.membresias.deportista_id', '=', 'clientes.deportistas.id')
            ->leftJoin('personas.personas as p', 'clientes.deportistas.persona_id', '=', 'p.id')
            ->leftJoin('seguridad.users', 'clientes.deportistas.usuario_id', '=', 'seguridad.users.id')
            ->join('membresias.planes', 'membresias.membresias.plan_id', '=', 'membresias.planes.id')
            ->leftJoin('institucional.sedes', 'membresias.membresias.sede_id', '=', 'institucional.sedes.id_sede')
            ->leftJoin('configuracion.estados_catalogo as estado_cfg', 'membresias.membresias.estado_id', '=', 'estado_cfg.id')
            ->select(
                'membresias.membresias.*',
                'clientes.deportistas.codigo_deportista',
                DB::raw('COALESCE(p.nombre_completo, seguridad.users.name) as deportista_nombre'),
                DB::raw('COALESCE(p.email, seguridad.users.email) as deportista_email'),
                'membresias.planes.nombre as plan_nombre',
                'membresias.planes.tipo_producto',
                'membresias.planes.tipo_cobro',
                'institucional.sedes.nombre as sede_nombre',
                'estado_cfg.codigo as estado_codigo',
                'estado_cfg.valor_interno as estado_valor',
                'estado_cfg.nombre as estado_nombre',
                'estado_cfg.color as estado_color'
            );

        if ($request->has('deportista_id')) {
            $consulta->where('membresias.membresias.deportista_id', $request->deportista_id);
        }

        if (!empty($busqueda)) {
            $busqueda = mb_strtolower($busqueda);
            $consulta->where(function ($q) use ($busqueda) {
                $q->whereRaw('LOWER(membresias.membresias.codigo_contrato) LIKE ?', ["%{$busqueda}%"])
                  ->orWhereRaw('LOWER(COALESCE(p.nombre_completo, seguridad.users.name)) LIKE ?', ["%{$busqueda}%"])
                  ->orWhereRaw('LOWER(COALESCE(p.email, seguridad.users.email)) LIKE ?', ["%{$busqueda}%"])
                  ->orWhereRaw('LOWER(clientes.deportistas.codigo_deportista) LIKE ?', ["%{$busqueda}%"])
                  ->orWhereRaw('LOWER(membresias.planes.nombre) LIKE ?', ["%{$busqueda}%"])
                  ->orWhereRaw('LOWER(COALESCE(estado_cfg.nombre, membresias.membresias.estado)) LIKE ?', ["%{$busqueda}%"]);
            });
        }

        $this->aplicarFiltro($consulta, 'membresias.membresias.codigo_contrato', $codigo);
        $this->aplicarFiltro($consulta, 'seguridad.users.name', $cliente);
        $this->aplicarFiltro($consulta, 'membresias.planes.nombre', $plan);
        $this->aplicarFiltro($consulta, 'membresias.membresias.estado', $estado);

        $membresias = $consulta
            ->orderBy('membresias.membresias.created_at', 'desc')
            ->paginate($porPagina, ['*'], 'page', $pagina);

        $items = collect($membresias->items())
            ->map(fn ($membresia) => $this->membresiaServicio->obtenerMembresiaConRelaciones((int) $membresia->id))
            ->filter()
            ->values();

        return ApiResponse::exito('Membresías consultadas', $items, [
            'pagina_actual' => $membresias->currentPage(),
            'por_pagina' => $membresias->perPage(),
            'total' => $membresias->total(),
            'ultima_pagina' => $membresias->lastPage(),
            'opciones_filtro' => $this->opcionesFiltro(),
            'estados' => $this->estadosMembresia(),
        ]);
    }

    public function store(Request $request)
    {
        $validados = $request->validate([
            'deportista_id' => 'required|exists:pgsql.clientes.deportistas,id',
            'plan_id' => 'required|exists:pgsql.membresias.planes,id',
            'modalidad_id' => 'nullable|integer|exists:pgsql.membresias.plan_modalidades,id',
            'sede_id' => 'nullable|exists:pgsql.institucional.sedes,id_sede',
            'sedes_habilitadas' => 'required|array|min:1',
            'sedes_habilitadas.*' => 'required|integer|distinct|exists:pgsql.institucional.sedes,id_sede',
            'asignaciones_entrenador' => 'nullable|array',
            'asignaciones_entrenador.*.sede_id' => 'required|integer|exists:pgsql.institucional.sedes,id_sede',
            'asignaciones_entrenador.*.entrenador_id' => 'required|integer|exists:pgsql.entrenamiento.entrenadores,id',
            'asignaciones_entrenador.*.horario_bloque_id' => 'required|integer|exists:pgsql.agenda.horario_bloques,id',
            'fecha_inicio' => 'required|date',
            'vigencia_fin' => 'nullable|date',
            'cantidad_periodos_contratados' => 'sometimes|integer|min:1|max:36',
            'fecha_primer_pago' => 'nullable|date',
            // Contratos nuevos pueden enviar solo dia_pago. Las integraciones
            // anteriores que envían fecha_primer_pago siguen siendo compatibles.
            'dias_gracia' => 'integer|min:0',
            'dia_pago' => 'nullable|integer|min:1|max:31|required_if:generar_venta_automatica,true',
            'generar_venta_automatica' => 'boolean',
            'renovacion_automatica' => 'boolean',
            'fecha_congelacion_inicio' => 'nullable|required_with:fecha_congelacion_fin|date',
            'fecha_congelacion_fin' => 'nullable|required_with:fecha_congelacion_inicio|date|after_or_equal:fecha_congelacion_inicio',
            'descuento' => 'nullable|array',
            'descuento.tipo' => 'required_with:descuento|in:PORCENTAJE,FIJO',
            'descuento.valor' => 'required_with:descuento|numeric|gt:0',
            'descuento.motivo' => 'required_with:descuento|string|max:500',
            'descuento.fecha_inicio' => 'required_with:descuento|date',
            'descuento.fecha_fin' => 'nullable|date|after_or_equal:descuento.fecha_inicio',
            'descuento.sede_id' => 'nullable|integer|exists:pgsql.institucional.sedes,id_sede',
            // Varios descuentos al contratar: uno general y/o uno por sede.
            'descuentos' => 'nullable|array|max:10',
            'descuentos.*.tipo' => 'required|in:PORCENTAJE,FIJO',
            'descuentos.*.valor' => 'required|numeric|gt:0',
            'descuentos.*.motivo' => 'required|string|max:500',
            'descuentos.*.fecha_inicio' => 'required|date',
            'descuentos.*.fecha_fin' => 'nullable|date',
            'descuentos.*.sede_id' => 'nullable|integer|exists:pgsql.institucional.sedes,id_sede',
        ]);

        // El pase necesita fecha de fin; la venta directa desde caja no pasa por aquí.
        if (empty($validados['vigencia_fin'])
            && DB::table('membresias.planes')->where('id', $validados['plan_id'])->value('tipo_producto') === 'PASE_DIARIO') {
            throw ValidationException::withMessages(['vigencia_fin' => 'Indica la fecha de fin de la vigencia del pase.']);
        }
        if (! empty($validados['vigencia_fin']) && $validados['vigencia_fin'] < $validados['fecha_inicio']) {
            throw ValidationException::withMessages(['vigencia_fin' => 'La fecha de fin no puede ser anterior a la fecha de inicio.']);
        }

        $validados['sede_id'] = (int) collect($validados['sedes_habilitadas'])->first();
        $this->validarDeportistaActual((int) $validados['deportista_id']);
        $this->validarConfiguracionMembresia(
            (int) $validados['plan_id'],
            (int) $validados['deportista_id'],
            (int) $validados['sede_id'],
            $validados['sedes_habilitadas'],
            $validados['asignaciones_entrenador'] ?? [],
            isset($validados['modalidad_id']) ? (int) $validados['modalidad_id'] : null,
            true
        );
        $planConfigurado = DB::table('membresias.planes')->where('id', $validados['plan_id'])->first();
        $duplicada = DB::table('membresias.membresias')
            ->where('deportista_id', $validados['deportista_id'])
            ->where('plan_id', $validados['plan_id'])
            ->whereNotIn('estado', ['CANCELADA', 'VENCIDA'])
            ->exists();
        if ($duplicada) {
            throw ValidationException::withMessages([
                'plan_id' => 'El cliente ya tiene una membresía vigente o pendiente para este plan.',
            ]);
        }
        // Un pase diario no tiene calendario de cuotas ni día de pago, aunque el
        // formulario envíe la cantidad de períodos por defecto.
        if (mb_strtoupper((string) ($planConfigurado->tipo_producto ?? '')) === 'PASE_DIARIO') {
            unset($validados['cantidad_periodos_contratados'], $validados['fecha_primer_pago']);
        }
        $contratoProgramado = array_key_exists('cantidad_periodos_contratados', $validados);
        if ($contratoProgramado) {
            $diaFijo = isset($validados['dia_pago']) ? (int) $validados['dia_pago'] : null;
            if ($diaFijo === null && ! empty($validados['fecha_primer_pago'])) {
                $diaFijo = (int) \Carbon\Carbon::parse($validados['fecha_primer_pago'])->day;
            }
            if (! $diaFijo) {
                throw ValidationException::withMessages([
                    'dia_pago' => 'Ingresa el día de pago entre 1 y 31.',
                ]);
            }

            $fechaDerivada = \App\Services\Membresias\ContratoCuotasServicio::primeraFechaPagoPorDia(
                $validados['fecha_inicio'],
                $diaFijo
            );
            // Si se envían ambos datos, no admitir condiciones contradictorias.
            if (! empty($validados['fecha_primer_pago']) && $validados['fecha_primer_pago'] !== $fechaDerivada) {
                throw ValidationException::withMessages([
                    'fecha_primer_pago' => 'La primera fecha de pago debe coincidir con el día mensual elegido.',
                ]);
            }
            $validados['dia_pago'] = $diaFijo;
            $validados['fecha_primer_pago'] = $fechaDerivada;
        }
        if ($contratoProgramado && ($validados['generar_venta_automatica'] ?? false)) {
            throw ValidationException::withMessages([
                'generar_venta_automatica' => 'El calendario contractual reemplaza el cobro automático heredado.',
            ]);
        }
        $generarVenta = $contratoProgramado
            ? true
            : $this->debeGenerarVentaAlAsignar($planConfigurado);

        [$membresia, $venta] = DB::transaction(function () use ($validados, $generarVenta, $request): array {
            // Estos parámetros pertenecen al contrato, no al INSERT básico de membresías.
            $datosMembresia = $validados;
            unset($datosMembresia['cantidad_periodos_contratados'], $datosMembresia['fecha_primer_pago']);
            $membresia = $this->membresiaServicio->crear($datosMembresia);
            if (isset($validados['cantidad_periodos_contratados'])) {
                $this->contratoCuotas->programar(
                    (int) $membresia->id,
                    (int) $validados['cantidad_periodos_contratados'],
                    $validados['fecha_primer_pago']
                );
            }
            if (!empty($validados['descuento'])) {
                $this->registrarDescuentoMembresia($validados['descuento'], $membresia, (int) $request->user()->id);
            }
            foreach ($validados['descuentos'] ?? [] as $descuento) {
                $this->registrarDescuentoMembresia($descuento, $membresia, (int) $request->user()->id);
            }
            $venta = null;
            $plan = DB::table('membresias.planes')->where('id', $membresia->plan_id)->first();

            if ($generarVenta) {
                $beneficio = $this->descuentos->resolver(
                    (int) $membresia->deportista_id, (int) $membresia->plan_id,
                    $membresia->modalidad_id ? (int) $membresia->modalidad_id : null,
                    // El descuento se evalúa en la fecha de inicio del período que se vende, no en la de hoy.
                    substr((string) $membresia->fecha_inicio, 0, 10), (float) $membresia->precio_aplicado,
                    $membresia->sede_id ? (int) $membresia->sede_id : null
                );
                $venta = $this->ventaServicio->guardarVenta([
                    'cliente_id' => $membresia->deportista_id,
                    'membresia_id' => $membresia->id,
                    'caja_id' => null,
                    'origen_tipo' => 'MEMBRESIA_ASIGNACION',
                    'origen_id' => $membresia->id,
                    'generado_por_tipo' => 'USUARIO',
                    'tipo_venta' => ($plan->tipo_producto ?? 'MEMBRESIA') === 'PASE_DIARIO' ? 'SERVICIO' : 'MEMBRESIA',
                    'concepto' => $plan->nombre . ' - ' . $membresia->codigo_contrato,
                    'subtotal' => $membresia->precio_aplicado,
                    'descuento' => $beneficio['importe_descuento'],
                    'impuesto' => 0,
                    'total' => $beneficio['total'],
                    'estado' => 'PENDIENTE',
                    'observaciones' => 'Venta generada automáticamente desde Membresías.',
                    'detalle' => [
                        'tipo_item' => 'MEMBRESIA',
                        'referencia_id' => (int) $plan->id,
                        'descripcion' => $plan->nombre,
                        'cantidad' => 1,
                        'precio_unitario' => $membresia->precio_aplicado,
                        'total_linea' => $membresia->precio_aplicado,
                    ],
                ], null, $request->user()?->id);

                $periodoId = DB::table('membresias.membresia_periodos')
                    ->where('membresia_id', $membresia->id)
                    ->where('numero_periodo', 1)
                    ->value('id');

                if ($periodoId) {
                    DB::table('membresias.membresia_periodos')->where('id', $periodoId)->update([
                        'descuento_id' => $beneficio['descuento_id'],
                        'descuento_importe' => $beneficio['importe_descuento'],
                        'updated_at' => now(),
                    ]);
                    $this->membresiaServicio->vincularVentaPeriodo((int) $periodoId, (int) $venta->id);
                    if (isset($validados['cantidad_periodos_contratados'])) {
                        $this->contratoCuotas->vincularPrimeraVenta(
                            (int) $membresia->id,
                            (int) $venta->id,
                            (float) $venta->total
                        );
                        DB::table('cuentas_cobrar.cuentas')
                            ->where('venta_id', $venta->id)
                            ->update(['fecha_vencimiento' => $validados['fecha_primer_pago'], 'updated_at' => now()]);
                    }
                }
            }

            return [$membresia, $venta];
        });

        $respuesta = (array) $this->membresiaServicio->obtenerMembresiaConRelaciones((int) $membresia->id);
        if ($venta) {
            $respuesta['venta_id'] = $venta->id;
            $respuesta['venta_numero'] = $venta->numero;
        }

        return ApiResponse::exito(
            $venta ? 'Membresía creada y venta generada correctamente.' : 'Membresía creada correctamente.',
            $respuesta,
            [],
            201
        );
    }

    /** Anula una renovación programada (sin venta), con motivo; queda en el historial. */
    public function anularRenovacion(Request $request, int $id, int $periodoId)
    {
        $datos = $request->validate([
            'motivo' => 'required|string|min:8|max:500',
            'apagar_renovacion' => 'boolean',
        ]);

        return ApiResponse::exito('Renovación anulada.', app(\App\Services\Membresias\RenovacionContratoProgramadoServicio::class)
            ->anular($id, $periodoId, $datos['motivo'], (bool) ($datos['apagar_renovacion'] ?? true), $request->user()?->id));
    }

    public function historialIntegral(Request $request, int $id)
    {
        // Historial de solo lectura: permiso de membresías validado por la ruta.
        // Renovaciones y demás cambios continúan sujetos al alcance de sede.
        return ApiResponse::exito(
            'Historial integral del contrato.',
            $this->historialIntegral->consultar($id)
        );
    }

    public function expediente(Request $request, int $id)
    {
        $this->validarAlcanceRenovacion($request, $id);
        return ApiResponse::exito('Expediente integral del contrato.',
            $this->expedienteServicio->consultar($id));
    }

    private function validarAlcanceRenovacion(Request $request, int $id): void
    {
        $usuarioId = (int) $request->user()->id;
        $sedeId = $this->alcanceOperativo->sedeDeMembresia($id);
        if (! $sedeId || ! in_array($sedeId, $this->alcanceOperativo->sedesPermitidas($usuarioId), true)) {
            throw ValidationException::withMessages([
                'sede_id' => 'No tienes acceso operativo a la sede del contrato para renovar.',
            ]);
        }
        $this->alcanceOperativo->validarSede($usuarioId, $sedeId);
    }

    public function previsualizarRenovacionProgramada(Request $request, int $id)
    {
        $this->validarAlcanceRenovacion($request, $id);
        $fechaInicio = $request->validate(['fecha_inicio' => 'nullable|date'])['fecha_inicio'] ?? null;

        return ApiResponse::exito('Vista previa de renovación del contrato.',
            $this->renovacionProgramada->previsualizar($id, false, null, $fechaInicio));
    }

    /** Vista previa para renovar un contrato vencido hace pocos días (desde el día siguiente al fin o desde hoy). */
    public function previsualizarRenovacionVencida(Request $request, int $id)
    {
        $this->validarAlcanceRenovacion($request, $id);
        $datos = $request->validate(['desde' => 'sometimes|in:SIGUIENTE,HOY', 'fecha_inicio' => 'nullable|date']);

        return ApiResponse::exito('Vista previa de la renovación del contrato vencido.',
            $this->renovacionProgramada->previsualizar($id, false, $datos['desde'] ?? 'SIGUIENTE', $datos['fecha_inicio'] ?? null));
    }

    public function renovarVencida(Request $request, int $id)
    {
        $this->validarAlcanceRenovacion($request, $id);
        $datos = $request->validate([
            'desde' => 'required|in:SIGUIENTE,HOY',
            'fecha_inicio' => 'nullable|date',
            'renovacion_automatica' => 'sometimes|boolean',
            'motivo' => 'required|string|min:8|max:500',
        ]);
        $resultado = $this->renovacionProgramada->renovarVencida($id, $datos['desde'],
            (bool) ($datos['renovacion_automatica'] ?? false), $datos['motivo'], (int) $request->user()->id, $datos['fecha_inicio'] ?? null);
        $this->auditar('membresias', 'RENOVAR_VENCIDA', 'membresias.membresias', $id, null, $resultado);

        return ApiResponse::exito($resultado['venta']
            ? "Contrato renovado. La venta {$resultado['venta']->numero} está en Ventas para cobrarla."
            : 'Contrato renovado.', $resultado);
    }

    public function registrarRenovacionProgramada(Request $request, int $id)
    {
        $this->validarAlcanceRenovacion($request, $id);
        $datos = $request->validate(['cobrar_ahora' => 'sometimes|boolean', 'fecha_inicio' => 'nullable|date']);
        $cobrarAhora = (bool) ($datos['cobrar_ahora'] ?? false);
        $fechaInicio = $datos['fecha_inicio'] ?? null;
        $usuarioId = (int) $request->user()->id;

        // Con "cobrar ahora", la renovación y su venta anticipada se guardan juntas.
        $resultado = DB::transaction(function () use ($id, $usuarioId, $cobrarAhora, $fechaInicio): array {
            $renovacion = $this->renovacionProgramada->registrar($id, $usuarioId, 'RENOVACION_MANUAL',
                'Renovación manual del mismo contrato, sin venta anticipada.', $fechaInicio);
            if ($cobrarAhora) {
                $ventaId = app(\App\Services\Membresias\EmisionCuotasServicio::class)
                    ->emitirAnticipada((int) $renovacion['cuota_id'], $usuarioId);
                $renovacion['venta_anticipada'] = DB::table('ventas.ventas')->where('id', $ventaId)->first(['id', 'numero', 'total']);
            }
            return $renovacion;
        });

        return ApiResponse::exito($cobrarAhora
            ? 'Renovación registrada y venta emitida: cóbrala en Ventas.'
            : 'Período y cuota nuevos registrados en el contrato original.', $resultado);
    }

    /** Emite por adelantado la venta de una renovación programada para cobrarla hoy. */
    public function cobrarRenovacionAnticipada(Request $request, int $id, int $periodoId)
    {
        $this->validarAlcanceRenovacion($request, $id);
        $cuotaId = DB::table('membresias.membresia_cuotas')->where('membresia_id', $id)->where('periodo_id', $periodoId)->value('id');
        if (! $cuotaId) {
            throw ValidationException::withMessages(['periodo' => 'La renovación no pertenece a esta membresía.']);
        }
        $ventaId = app(\App\Services\Membresias\EmisionCuotasServicio::class)->emitirAnticipada((int) $cuotaId, (int) $request->user()->id);

        return ApiResponse::exito('Venta emitida: cóbrala en Ventas.',
            DB::table('ventas.ventas')->where('id', $ventaId)->first(['id', 'numero', 'total', 'estado']));
    }

    public function renovar(Request $request, int $id)
    {
        $membresia = DB::table('membresias.membresias')->where('id', $id)->first();
        if (! $membresia) {
            return response()->json(['mensaje' => 'Membresía no encontrada'], 404);
        }

        $plan = DB::table('membresias.planes')->where('id', $membresia->plan_id)->first();
        if (! $plan || ! ($plan->renovable ?? false)) {
            throw ValidationException::withMessages([
                'membresia_id' => 'El plan de esta membresía no permite renovación.',
            ]);
        }

        if (in_array(strtoupper((string) $membresia->estado), ['CANCELADA'], true)) {
            throw ValidationException::withMessages([
                'membresia_id' => 'Una membresía cancelada no puede renovarse.',
            ]);
        }

        if ($membresia->cantidad_periodos_contratados !== null) {
            throw ValidationException::withMessages([
                'membresia_id' => 'Este contrato tiene un calendario fijo de cuotas. Para renovarlo debe crearse una nueva contratación; no se permite agregar períodos fuera del contrato.',
            ]);
        }

        $periodoActual = DB::table('membresias.membresia_periodos')
            ->where('membresia_id', $id)
            ->orderByDesc('numero_periodo')
            ->first();

        if ($periodoActual?->venta_id) {
            $ventaActual = DB::table('ventas.ventas')->where('id', $periodoActual->venta_id)->first();

            if ($ventaActual && ! in_array(strtoupper((string) $ventaActual->estado), ['PAGADA', 'ANULADA'], true)) {
                throw ValidationException::withMessages([
                    'membresia_id' => 'El período actual todavía tiene un cobro pendiente. Debe pagarse antes de generar la siguiente renovación.',
                ]);
            }
        }

        [$periodo, $venta] = DB::transaction(function () use ($id, $plan, $request): array {
            $periodo = $this->membresiaServicio->crearSiguientePeriodo($id);
            $membresiaActualizada = DB::table('membresias.membresias')->where('id', $id)->first();
            // Sin este registro la renovación manual no aparece en la pestaña Renovaciones.
            app(\App\Services\Membresias\HistorialComercialMembresiaServicio::class)->registrarContrato($id, 'RENOVACION_MANUAL', [
                'periodo_id' => (int) $periodo->id,
                'numero_periodo_nuevo' => (int) $periodo->numero_periodo,
                'fecha_inicio' => $periodo->fecha_inicio,
                'fecha_fin' => $periodo->fecha_fin,
                'precio' => $periodo->precio,
                'usuario_id' => $request->user()?->id,
            ], 'Renovación manual.');
            $venta = null;

            if ($plan->generar_venta ?? true) {
                $beneficio = $this->descuentos->resolver(
                    (int) $membresiaActualizada->deportista_id, (int) $membresiaActualizada->plan_id,
                    $membresiaActualizada->modalidad_id ? (int) $membresiaActualizada->modalidad_id : null,
                    substr((string) $periodo->fecha_inicio, 0, 10), (float) $periodo->precio,
                    $membresiaActualizada->sede_id ? (int) $membresiaActualizada->sede_id : null
                );
                $venta = $this->ventaServicio->guardarVenta([
                    'cliente_id' => $membresiaActualizada->deportista_id,
                    'membresia_id' => $id,
                    'caja_id' => null,
                    'origen_tipo' => 'MEMBRESIA_RENOVACION',
                    'origen_id' => $id,
                    'generado_por_tipo' => 'USUARIO',
                    'tipo_venta' => 'MEMBRESIA',
                    'concepto' => $plan->nombre
                        . ' - ' . $membresiaActualizada->codigo_contrato
                        . ' - Período ' . $periodo->numero_periodo
                        . ' (' . $periodo->fecha_inicio . ' al ' . $periodo->fecha_fin . ')',
                    'subtotal' => $periodo->precio,
                    'descuento' => $beneficio['importe_descuento'],
                    'impuesto' => 0,
                    'total' => $beneficio['total'],
                    'estado' => 'PENDIENTE',
                    'observaciones' => 'Cobro generado por renovación de membresía.',
                    'detalle' => [
                        'tipo_item' => 'MEMBRESIA',
                        'referencia_id' => (int) $plan->id,
                        'descripcion' => $plan->nombre . ' - Período ' . $periodo->numero_periodo,
                        'cantidad' => 1,
                        'precio_unitario' => $periodo->precio,
                        'total_linea' => $periodo->precio,
                    ],
                ], null, $request->user()?->id);

                DB::table('membresias.membresia_periodos')->where('id', $periodo->id)->update([
                    'descuento_id' => $beneficio['descuento_id'],
                    'descuento_importe' => $beneficio['importe_descuento'],
                    'updated_at' => now(),
                ]);
                $this->membresiaServicio->vincularVentaPeriodo((int) $periodo->id, (int) $venta->id);
            }

            return [$periodo, $venta];
        });

        $respuesta = [
            'membresia' => $this->membresiaServicio->obtenerMembresiaConRelaciones($id),
            'periodo' => $periodo,
            'venta_id' => $venta?->id,
            'venta_numero' => $venta?->numero,
        ];

        return ApiResponse::exito(
            $venta
                ? 'Membresía renovada y nuevo cobro generado.'
                : 'Membresía renovada correctamente.',
            $respuesta
        );
    }

    public function show($id)
    {
        $membresia = $this->membresiaServicio->obtenerMembresiaConRelaciones($id);
        if (!$membresia) return response()->json(['mensaje' => 'Membresía no encontrada'], 404);
        return ApiResponse::exito('Membresía consultada.', (array) $membresia);
    }

    public function update(Request $request, $id)
    {
        $membresia = DB::table('membresias.membresias')->where('id', $id)->first();
        if (!$membresia) return response()->json(['mensaje' => 'Membresía no encontrada'], 404);

        if ($request->filled('estado')) {
            $request->merge(['estado' => strtoupper((string) $request->input('estado'))]);
        }

        // La edición administrativa nunca debe simular una congelación o reactivación.
        // Ambas operaciones requieren movimiento, suspensión y trazabilidad transaccional.
        $estadoSolicitado = strtoupper((string) $request->input('estado', $membresia->estado));
        $estadoActual = strtoupper((string) $membresia->estado);
        if ($estadoSolicitado !== $estadoActual) {
            throw ValidationException::withMessages([
                'estado' => 'El estado contractual no se edita directamente. Utiliza Gestión del ciclo de vida, pagos, renovación o cancelación según corresponda.',
            ]);
        }
        if ($request->filled('fecha_congelacion_inicio') || $request->filled('fecha_congelacion_fin')) {
            throw ValidationException::withMessages([
                'fecha_congelacion_inicio' => 'La congelación se realiza en Gestión del ciclo de vida, no mediante edición administrativa.',
            ]);
        }

        $validados = $request->validate([
            'sede_id' => 'nullable|exists:pgsql.institucional.sedes,id_sede',
            'modalidad_id' => 'nullable|integer|exists:pgsql.membresias.plan_modalidades,id',
            'sedes_habilitadas' => 'required|array|min:1',
            'sedes_habilitadas.*' => 'required|integer|distinct|exists:pgsql.institucional.sedes,id_sede',
            'asignaciones_entrenador' => 'nullable|array',
            'asignaciones_entrenador.*.sede_id' => 'required|integer|exists:pgsql.institucional.sedes,id_sede',
            'asignaciones_entrenador.*.entrenador_id' => 'required|integer|exists:pgsql.entrenamiento.entrenadores,id',
            'asignaciones_entrenador.*.horario_bloque_id' => 'required|integer|exists:pgsql.agenda.horario_bloques,id',
            'fecha_inicio' => $membresia->cantidad_periodos_contratados !== null ? 'prohibited' : 'required|date',
            'estado' => [
                'required',
                'string',
                Rule::exists('pgsql.configuracion.estados_catalogo', 'valor_interno')
                    ->where(fn ($q) => $q->where('entidad', 'MEMBRESIA')->where('activo', true)),
            ],
            'dias_gracia' => 'integer|min:0',
            'dia_pago' => 'nullable|integer|min:1|max:31|required_if:generar_venta_automatica,true',
            'generar_venta_automatica' => 'boolean',
            'renovacion_automatica' => 'boolean',
            'fecha_congelacion_inicio' => 'nullable|required_with:fecha_congelacion_fin|date',
            'fecha_congelacion_fin' => 'nullable|required_with:fecha_congelacion_inicio|date|after_or_equal:fecha_congelacion_inicio',
            'descuento' => 'nullable|array',
            'descuento.id' => 'nullable|integer|exists:pgsql.membresias.descuentos_deportistas,id',
            'descuento_desactivar_id' => 'nullable|integer|exists:pgsql.membresias.descuentos_deportistas,id',
            'descuento.tipo' => 'required_with:descuento|in:PORCENTAJE,FIJO',
            'descuento.valor' => 'required_with:descuento|numeric|gt:0',
            'descuento.motivo' => 'required_with:descuento|string|max:500',
            'descuento.fecha_inicio' => 'required_with:descuento|date',
            'descuento.fecha_fin' => 'nullable|date|after_or_equal:descuento.fecha_inicio',
            'descuento.sede_id' => 'nullable|integer|exists:pgsql.institucional.sedes,id_sede',
        ]);

        $planActual = DB::table('membresias.planes')->where('id', $membresia->plan_id)->first();
        if (strtoupper((string) ($validados['estado'] ?? $membresia->estado)) === 'ACTIVA' && ($planActual->requiere_pago ?? true)) {
            $ventaPagada = DB::table('ventas.ventas')
                ->where('membresia_id', $membresia->id)
                ->where('estado', 'PAGADA')
                ->exists();
            if (! $ventaPagada) {
                throw ValidationException::withMessages([
                    'estado' => 'La membresía solo puede activarse después de confirmar su pago.',
                ]);
            }
        }
        $generarVenta = $this->debeGenerarVentaAlAsignar($planActual);

        $sedesHabilitadas = collect($validados['sedes_habilitadas'])->map(fn ($id) => (int) $id)->values();
        $sedeActual = (int) ($membresia->sede_id ?? 0);
        $sedeSolicitada = (int) ($validados['sede_id'] ?? $sedeActual);
        if (! $sedesHabilitadas->contains($sedeSolicitada)) {
            throw ValidationException::withMessages([
                'sede_id' => 'La sede principal debe estar entre las sedes autorizadas.',
            ]);
        }
        $validados['sede_id'] = $sedeSolicitada;
        $sedeValidacion = (int) $validados['sede_id'];
        $modalidadValidacion = array_key_exists('modalidad_id', $validados)
            ? ($validados['modalidad_id'] ? (int) $validados['modalidad_id'] : null)
            : ($membresia->modalidad_id ? (int) $membresia->modalidad_id : null);

        $this->validarConfiguracionMembresia(
            (int) $membresia->plan_id,
            (int) $membresia->deportista_id,
            $sedeValidacion,
            $validados['sedes_habilitadas'],
            $validados['asignaciones_entrenador'] ?? [],
            $modalidadValidacion,
            false
        );

        $membresiaActualizada = DB::transaction(function () use ($id, $validados, $generarVenta, $request, $membresia) {
            $camposSeguimiento = [
                'estado', 'dias_gracia', 'sede_id', 'fecha_inicio', 'fecha_fin',
                'dia_pago', 'renovacion_automatica', 'modalidad_id', 'precio_aplicado',
                'fecha_congelacion_inicio', 'fecha_congelacion_fin',
            ];
            $cargarEstado = function () use ($id, $camposSeguimiento): array {
                $registro = DB::table('membresias.membresias')->where('id', $id)->first();
                $campos = [];
                foreach ($camposSeguimiento as $campo) {
                    $campos[$campo] = $registro->{$campo} ?? null;
                }
                $campos['sedes_autorizadas'] = DB::table('membresias.membresia_sedes')
                    ->where('membresia_id', $id)
                    ->where('activo', true)
                    ->orderBy('sede_id')
                    ->pluck('sede_id')->map(fn ($sede) => (int) $sede)->all();

                $campos['descuentos'] = DB::table('membresias.descuentos_deportistas')
                    ->where('deportista_id', $registro->deportista_id)
                    ->where('plan_id', $registro->plan_id)
                    ->where('modalidad_id', $registro->modalidad_id)
                    ->orderBy('id')
                    ->get(['id', 'tipo', 'valor', 'motivo', 'fecha_inicio', 'fecha_fin', 'activo'])
                    ->map(fn ($d) => (array) $d)->all();
                return $campos;
            };
            $estadoAnterior = $cargarEstado();
            $actualizada = $this->membresiaServicio->actualizar($id, $validados);
            if (!empty($validados['descuento'])) {
                $membresiaParaDescuento = DB::table('membresias.membresias')->where('id', $id)->first();
                $descuentoDatos = $validados['descuento'];
                $descuentoId = (int) ($descuentoDatos['id'] ?? 0);
                unset($descuentoDatos['id']);
                if ($descuentoId) {
                    $anterior = DB::table('membresias.descuentos_deportistas')
                        ->where('id', $descuentoId)
                        ->where('deportista_id', $membresiaParaDescuento->deportista_id)
                        ->where('plan_id', $membresiaParaDescuento->plan_id)
                        ->first();
                    if (! $anterior || (int) ($anterior->modalidad_id ?? 0) !== (int) ($membresiaParaDescuento->modalidad_id ?? 0)) {
                        throw ValidationException::withMessages(['descuento.id' => 'El descuento seleccionado no corresponde a esta membresía.']);
                    }
                    $this->descuentos->actualizar($descuentoId, $descuentoDatos, (int) $request->user()->id);
                } else {
                    $this->registrarDescuentoMembresia($descuentoDatos, $membresiaParaDescuento, (int) $request->user()->id);
                }
            }

            if (!empty($validados['descuento_desactivar_id'])) {
                $beneficioId = (int) $validados['descuento_desactivar_id'];
                $beneficio = DB::table('membresias.descuentos_deportistas')
                    ->where('id', $beneficioId)
                    ->where('deportista_id', $actualizada->deportista_id)
                    ->where('plan_id', $actualizada->plan_id)
                    ->first();
                if (! $beneficio || (int) ($beneficio->modalidad_id ?? 0) !== (int) ($actualizada->modalidad_id ?? 0)) {
                    throw ValidationException::withMessages(['descuento_desactivar_id' => 'El descuento no pertenece a esta membresía.']);
                }
                $this->descuentos->actualizar($beneficioId, ['activo' => false], (int) $request->user()->id);
            }

            // Editar no decide la facturación cuando el plan cobra por caja o por cobro
            // programado: sus ventas pendientes son deudas reales y no deben anularse.
            if ($membresia->cantidad_periodos_contratados === null && $generarVenta) {
                $this->sincronizarFacturacion((int) $id, $generarVenta, $request);
            }
            $estadoPosterior = $cargarEstado();
            $cambios = [];
            foreach ($estadoAnterior as $campo => $valorAnterior) {
                $valorNuevo = $estadoPosterior[$campo];
                if (json_encode($valorAnterior) !== json_encode($valorNuevo)) {
                    $cambios[$campo] = ['antes' => $valorAnterior, 'despues' => $valorNuevo];
                }
            }
            if ($cambios !== []) {
                app(\App\Services\Membresias\HistorialComercialMembresiaServicio::class)
                    ->registrarContrato((int) $id, 'EDICION_ADMINISTRATIVA', [
                        'cambios' => $cambios,
                        'contrato_original_conservado' => true,
                    ]);
            }
            $actualizada = $this->membresiaServicio->obtenerMembresiaConRelaciones((int) $id);

            return $actualizada;
        });

        return ApiResponse::exito('Membresía actualizada correctamente.', (array) $membresiaActualizada);
    }

    private function registrarDescuentoMembresia(array $datos, object $membresia, int $usuarioId): void
    {
        if ($datos['tipo'] === 'PORCENTAJE' && (float) $datos['valor'] > 100) {
            throw ValidationException::withMessages(['descuento.valor' => 'El porcentaje no puede superar el 100 %.']);
        }

        // Un descuento de sede solo vale en una sede autorizada de la membresía.
        $sedeDescuento = ! empty($datos['sede_id']) ? (int) $datos['sede_id'] : null;
        if ($sedeDescuento && ! DB::table('membresias.membresia_sedes')->where('membresia_id', $membresia->id)
            ->where('sede_id', $sedeDescuento)->where('activo', true)->exists()) {
            throw ValidationException::withMessages(['descuento.sede_id' => 'La sede del descuento debe estar entre las sedes autorizadas.']);
        }

        // El beneficio no puede superar el importe realmente aplicado al contrato
        // (o la tarifa de su sede). Dejarlo pasar crearía descuentos imposibles de interpretar.
        $precio = round($sedeDescuento
            ? $this->membresiaServicio->resolverPrecio((int) $membresia->plan_id, $sedeDescuento, $membresia->modalidad_id)
            : (float) $membresia->precio_aplicado, 2);
        $valor = round((float) $datos['valor'], 2);
        if ($datos['tipo'] === 'FIJO' && $valor > $precio) {
            throw ValidationException::withMessages([
                'descuento.valor' => 'El descuento fijo de $' . number_format($valor, 2)
                    . ' supera el precio del plan ($' . number_format($precio, 2)
                    . '). Ingresa un valor menor o igual al precio.',
            ]);
        }

        // Se registra como cualquier descuento del contrato: valida fechas (puede seguir en las
        // renovaciones si el contrato se renueva) y queda en el historial desde la contratación.
        app(\App\Services\Membresias\ContratoMembresiaServicio::class)->registrarDescuento((int) $membresia->id, [
            'tipo' => $datos['tipo'],
            'valor' => (float) $datos['valor'],
            'motivo' => trim($datos['motivo']),
            'fecha_inicio' => $datos['fecha_inicio'],
            'fecha_fin' => $datos['fecha_fin'] ?? null,
            'sede_id' => $sedeDescuento,
        ], $usuarioId);
    }

    private function sincronizarFacturacion(int $membresiaId, bool $generarVenta, Request $request): void
    {
        $membresia = DB::table('membresias.membresias')->where('id', $membresiaId)->first();
        $plan = DB::table('membresias.planes')->where('id', $membresia->plan_id)->first();

        $venta = DB::table('ventas.ventas')
            ->where('membresia_id', $membresiaId)
            ->where('estado', '!=', 'ANULADA')
            ->orderByDesc('id')
            ->first();

        if ($generarVenta) {
            if ($venta || ! ($plan->generar_venta ?? true)) {
                return;
            }

            $ventaCreada = $this->ventaServicio->guardarVenta([
                'cliente_id' => $membresia->deportista_id,
                'membresia_id' => $membresiaId,
                'caja_id' => null,
                'origen_tipo' => 'MEMBRESIA_ASIGNACION',
                'origen_id' => $membresiaId,
                'generado_por_tipo' => 'USUARIO',
                'tipo_venta' => ($plan->tipo_producto ?? 'MEMBRESIA') === 'PASE_DIARIO' ? 'SERVICIO' : 'MEMBRESIA',
                'concepto' => $plan->nombre . ' - ' . $membresia->codigo_contrato,
                'subtotal' => $membresia->precio_aplicado,
                'descuento' => 0,
                'impuesto' => 0,
                'total' => $membresia->precio_aplicado,
                'estado' => 'PENDIENTE',
                'observaciones' => 'Venta generada desde edición de Membresías.',
                'detalle' => [
                    'tipo_item' => 'MEMBRESIA',
                    'referencia_id' => (int) $plan->id,
                    'descripcion' => $plan->nombre,
                    'cantidad' => 1,
                    'precio_unitario' => $membresia->precio_aplicado,
                    'total_linea' => $membresia->precio_aplicado,
                ],
            ], null, $request->user()?->id);

            $periodoId = DB::table('membresias.membresia_periodos')
                ->where('membresia_id', $membresiaId)
                ->orderByDesc('numero_periodo')
                ->value('id');

            if ($periodoId) {
                $this->membresiaServicio->vincularVentaPeriodo((int) $periodoId, (int) $ventaCreada->id);
            }

            return;
        }

        if (! $venta) {
            return;
        }

        $pagado = (float) DB::table('ventas.pagos')
            ->where('venta_id', $venta->id)
            ->where('estado', 'CONFIRMADO')
            ->sum('monto');

        if ($pagado > 0 || in_array(strtoupper((string) $venta->estado), ['PARCIAL', 'PAGADA'], true)) {
            throw ValidationException::withMessages([
                'generar_venta' => 'No se puede desactivar la facturación porque la venta ya tiene pagos confirmados.',
            ]);
        }

        $estadoAnuladaId = DB::table('configuracion.estados_catalogo')
            ->where('entidad', 'VENTA')
            ->where('valor_interno', 'ANULADA')
            ->where('activo', true)
            ->value('id');

        DB::table('ventas.ventas')->where('id', $venta->id)->update([
            'estado' => 'ANULADA',
            'estado_id' => $estadoAnuladaId,
            'observaciones' => trim(($venta->observaciones ? $venta->observaciones . ' ' : '') . 'Facturación desactivada desde Membresías.'),
            'updated_at' => now(),
        ]);

        DB::table('ventas.comprobantes')->where('venta_id', $venta->id)->update([
            'estado' => 'ANULADO',
            'updated_at' => now(),
        ]);
    }

    private function debeGenerarVentaAlAsignar(?object $plan): bool
    {
        if (! $plan) {
            return false;
        }

        if (mb_strtoupper((string) ($plan->tipo_producto ?? 'MEMBRESIA')) === 'PASE_DIARIO') {
            return false;
        }

        return (bool) ($plan->generar_venta ?? false) && (bool) ($plan->requiere_pago ?? true);
    }

    private function validarConfiguracionMembresia(
        int $planId,
        int $deportistaId,
        int $sedePrincipalId,
        array $sedesHabilitadas,
        array $asignaciones,
        ?int $modalidadId = null,
        bool $exigirModalidad = true
    ): void
    {
        $sedes = collect($sedesHabilitadas)->map(fn ($id) => (int) $id)->unique()->values();

        if (! $sedes->contains($sedePrincipalId)) {
            throw ValidationException::withMessages([
                'sedes_habilitadas' => 'La sede de contratación debe estar incluida entre las sedes habilitadas.',
            ]);
        }

        $plan = DB::table('membresias.planes')->where('id', $planId)->first();
        if (! $plan) {
            throw ValidationException::withMessages(['plan_id' => 'El plan seleccionado no existe.']);
        }

        if ($plan->requiere_modalidades ?? false) {
            if ($exigirModalidad && ! $modalidadId) {
                throw ValidationException::withMessages([
                    'modalidad_id' => 'Selecciona una modalidad para este plan.',
                ]);
            }

            if ($modalidadId) {
                $modalidadValida = DB::table('membresias.plan_modalidades')
                    ->where('id', $modalidadId)
                    ->where('plan_id', $planId)
                    ->where('activo', true)
                    ->exists();

                if (! $modalidadValida) {
                    throw ValidationException::withMessages([
                        'modalidad_id' => 'La modalidad seleccionada no pertenece al plan o está inactiva.',
                    ]);
                }
            }
        } elseif ($modalidadId) {
            throw ValidationException::withMessages([
                'modalidad_id' => 'Este plan no utiliza modalidades.',
            ]);
        }

        // El entrenador se asigna después de crear la membresía.
        // Si el usuario incluye asignaciones, se validan individualmente abajo.
        foreach ($asignaciones as $indice => $asignacion) {
            $sedeId = (int) ($asignacion['sede_id'] ?? 0);
            $entrenadorId = (int) ($asignacion['entrenador_id'] ?? 0);
            $horarioBloqueId = (int) ($asignacion['horario_bloque_id'] ?? 0);

            if (! $sedes->contains($sedeId)) {
                throw ValidationException::withMessages([
                    "asignaciones_entrenador.{$indice}.sede_id" => 'La asignación debe pertenecer a una sede habilitada en la membresía.',
                ]);
            }

            $valido = DB::table('entrenamiento.entrenadores as e')
                ->leftJoin('seguridad.users as u', 'u.id', '=', 'e.usuario_id')
                ->leftJoin('seguridad.cpu_userrole as r', 'r.id_userrole', '=', 'u.usr_tipo')
                ->join('agenda.horario_entrenadores as he', function ($join) use ($horarioBloqueId): void {
                    $join->on('he.entrenador_id', '=', 'e.id')
                        ->where('he.horario_bloque_id', '=', $horarioBloqueId)
                        ->where('he.activo', '=', true);
                })
                ->join('agenda.horarios_servicio as hs', function ($join) use ($sedeId, $horarioBloqueId): void {
                    $join->on('hs.horario_bloque_id', '=', 'he.horario_bloque_id')
                        ->where('hs.horario_bloque_id', '=', $horarioBloqueId)
                        ->where('hs.sede_id', '=', $sedeId)
                        ->where('hs.activo', '=', true);
                })
                ->where('e.id', $entrenadorId)
                ->where('e.estado', 'ACTIVO')
                ->where('r.role', 'ENTRENADOR')
                ->exists();

            if (! $valido) {
                throw ValidationException::withMessages([
                    "asignaciones_entrenador.{$indice}.entrenador_id" => 'El entrenador y horario seleccionados no están disponibles en esa sede.',
                ]);
            }
        }
    }

    private function validarDeportistaActual(int $deportistaId): void
    {
        $deportista = DB::table('clientes.deportistas')
            ->where('id', $deportistaId)
            ->first(['id', 'usuario_id', 'estado']);

        if (! $deportista) {
            throw ValidationException::withMessages([
                'deportista_id' => 'El cliente seleccionado no existe.',
            ]);
        }

        if (strtoupper((string) $deportista->estado) === 'INACTIVO') {
            throw ValidationException::withMessages([
                'deportista_id' => 'No se puede asignar una membresía a un cliente inactivo.',
            ]);
        }

        if (! $deportista->usuario_id) {
            return;
        }

        $rol = DB::table('seguridad.users')
            ->join('seguridad.cpu_userrole', 'seguridad.cpu_userrole.id_userrole', '=', 'seguridad.users.usr_tipo')
            ->where('seguridad.users.id', $deportista->usuario_id)
            ->value('seguridad.cpu_userrole.role');

        if ($rol !== 'DEPORTISTA') {
            throw ValidationException::withMessages([
                'deportista_id' => 'La cuenta asociada al cliente debe tener rol Deportista.',
            ]);
        }
    }

    private function aplicarFiltro($query, string $columna, mixed $valor): void
    {
        if (empty($valor)) return;
        $valores = is_array($valor) ? array_filter($valor) : [$valor];
        if (empty($valores)) return;
        if (is_array($valor)) { $query->whereIn($columna, $valores); return; }
        $texto = mb_strtolower($valor);
        $query->whereRaw("LOWER({$columna}) LIKE ?", ["%{$texto}%"]);
    }

    private function opcionesFiltro(): array
    {
        $base = DB::table('membresias.membresias')
            ->join('clientes.deportistas', 'membresias.membresias.deportista_id', '=', 'clientes.deportistas.id')
            ->leftJoin('personas.personas as p', 'clientes.deportistas.persona_id', '=', 'p.id')
            ->leftJoin('seguridad.users', 'clientes.deportistas.usuario_id', '=', 'seguridad.users.id')
            ->join('membresias.planes', 'membresias.membresias.plan_id', '=', 'membresias.planes.id')
            ->leftJoin('institucional.sedes', 'membresias.membresias.sede_id', '=', 'institucional.sedes.id_sede');

        return [
            'codigo' => (clone $base)->whereNotNull('codigo_contrato')->distinct()->orderBy('codigo_contrato')->pluck('codigo_contrato')->values(),
            'cliente' => (clone $base)
                ->selectRaw('COALESCE(p.nombre_completo, seguridad.users.name) as cliente_nombre')
                ->whereRaw('COALESCE(p.nombre_completo, seguridad.users.name) IS NOT NULL')
                ->distinct()
                ->orderBy('cliente_nombre')
                ->pluck('cliente_nombre')
                ->values(),
            'plan' => (clone $base)->whereNotNull('membresias.planes.nombre')->distinct()->orderBy('membresias.planes.nombre')->pluck('membresias.planes.nombre')->values(),
            'estado' => $this->estadosMembresia()->pluck('valor_interno')->values(),
        ];
    }

    private function estadosMembresia()
    {
        return DB::table('configuracion.estados_catalogo')
            ->where('entidad', 'MEMBRESIA')
            ->where('activo', true)
            ->orderBy('orden')
            ->get(['id', 'codigo', 'valor_interno', 'nombre', 'color', 'es_inicial', 'es_final']);
    }
}
