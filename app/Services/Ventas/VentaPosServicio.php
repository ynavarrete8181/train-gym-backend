<?php

namespace App\Services\Ventas;

use App\Services\Configuracion\EstadoCatalogoServicio;
use App\Services\Membresias\MembresiaServicio;
use App\Services\Membresias\DescuentoDeportistaServicio;
use App\Services\Seguridad\AlcanceOperativoService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class VentaPosServicio
{
    private const ESTADOS_PASE_CERRADO = ['CANCELADA', 'CONGELADA'];

    public function __construct(
        private readonly TurnoCajaServicio $turnos,
        private readonly VentaServicio $ventas,
        private readonly AlcanceOperativoService $alcance,
        private readonly EstadoCatalogoServicio $estados,
        private readonly MembresiaServicio $membresias,
        private readonly DescuentoDeportistaServicio $beneficios,
    ) {
    }

    public function contexto(int $usuarioId): array
    {
        $turno = $this->turnos->turnoAbiertoUsuario($usuarioId);
        if (! $turno) {
            return $this->contextoVacio();
        }

        $sedeId = (int) $turno->sede_id;

        $clientes = DB::table('clientes.deportistas as d')
            ->leftJoin('personas.personas as p', 'p.id', '=', 'd.persona_id')
            ->leftJoin('seguridad.users as u', 'u.id', '=', 'd.usuario_id')
            ->where('d.estado', 'ACTIVO')
            ->orderByRaw('COALESCE(p.nombre_completo, u.name, d.codigo_deportista)')
            ->get([
                'd.id',
                'd.codigo_deportista as codigo',
                'd.telefono',
                'd.sede_principal_id',
                DB::raw('COALESCE(p.nombre_completo, u.name) as nombre'),
                DB::raw('COALESCE(p.email, u.email) as email'),
                DB::raw('COALESCE(p.identificacion, u.cedula) as identificacion'),
            ]);

        $serviciosQuery = DB::table('servicios.servicios as s')
            ->join('agenda.horarios_servicio as h', function ($join) use ($sedeId): void {
                $join->on('h.servicio_id', '=', 's.id')
                    ->where('h.sede_id', '=', $sedeId)
                    ->where('h.activo', '=', true);
            })
            ->leftJoin('servicios.categorias_servicio as c', 'c.id', '=', 's.categoria_id')
            ->where('s.activo', true);

        $columnasServicios = [
            's.id',
            's.nombre',
            's.descripcion',
            's.duracion_minutos',
            's.requiere_reserva',
            'c.nombre as categoria',
        ];

        if (Schema::connection('pgsql')->hasTable('servicios.servicio_precios_sede')) {
            $serviciosQuery->leftJoin('servicios.servicio_precios_sede as ps', function ($join) use ($sedeId): void {
                $join->on('ps.servicio_id', '=', 's.id')
                    ->where('ps.sede_id', '=', $sedeId)
                    ->where('ps.activo', '=', true);
            });
            $columnasServicios[] = 'ps.precio';
        } else {
            $columnasServicios[] = DB::raw('NULL::numeric as precio');
        }

        $servicios = $serviciosQuery
            ->select($columnasServicios)
            ->distinct()
            ->orderBy('s.nombre')
            ->get();

        $planes = $this->planesPorSede($sedeId);
        $hoy = now('America/Guayaquil')->toDateString();

        $membresias = DB::table('membresias.membresias as m')
            ->join('membresias.planes as p', 'p.id', '=', 'm.plan_id')
            ->whereExists(function ($query) use ($sedeId): void {
                $query->selectRaw('1')->from('membresias.membresia_sedes as ms')
                    ->whereColumn('ms.membresia_id', 'm.id')
                    ->where('ms.sede_id', $sedeId)->where('ms.activo', true);
            })
            ->where(function ($query) use ($hoy): void {
                // El pase diario asignado queda libre para venderse cada día;
                // la membresía regular depende de su vigencia y congelaciones.
                // Si está cerrado también se muestra, para explicar por qué no se vende.
                $query->where('p.tipo_producto', 'PASE_DIARIO')->orWhere(function ($regular) use ($hoy): void {
                    $regular->where('p.tipo_producto', '!=', 'PASE_DIARIO')
                        ->whereNotIn('m.estado', ['CANCELADA', 'VENCIDA', 'CONGELADA'])
                        ->whereRaw("(m.fecha_fin IS NULL OR m.fecha_fin + (COALESCE(m.dias_gracia, 0) * INTERVAL '1 day') >= ?)", [$hoy]);
                });
            })
            ->orderBy('p.nombre')
            ->get([
                'm.id',
                'm.deportista_id as cliente_id',
                'm.plan_id',
                'm.modalidad_id',
                'm.codigo_contrato as codigo',
                'm.fecha_inicio',
                'm.fecha_fin',
                'm.vigencia_inicio',
                'm.vigencia_fin',
                'm.estado',
                'm.precio_aplicado as precio',
                'p.nombre',
                'p.tipo_producto',
                'p.requiere_entrenador',
            ])
            // Un mismo pase asignado más de una vez se presenta como una sola opción.
            ->groupBy(fn ($m) => $m->tipo_producto === 'PASE_DIARIO'
                ? "pase:{$m->cliente_id}:{$m->plan_id}" : "membresia:{$m->id}")
            // Entre varias asignaciones prevalece la que sigue abierta.
            ->map(fn ($grupo) => $grupo
                ->sortByDesc(fn ($m) => (in_array($m->estado, self::ESTADOS_PASE_CERRADO, true) || ($m->vigencia_fin && substr((string) $m->vigencia_fin, 0, 10) < $hoy) ? '0' : '1') . $m->fecha_inicio)
                ->first())
            ->sortBy('nombre')
            ->values();

        // Mostrar también los pases diarios que tienen una cuenta abierta.
        // El frontend puede consultar la membresía, pero no generar un cobro duplicado.
        $cuentasMembresia = collect();
        if ($membresias->isNotEmpty()) {
            $cuentasMembresia = DB::table('membresias.membresia_periodos as mp')
                ->join('ventas.ventas as v', 'v.id', '=', 'mp.venta_id')
                ->whereIn('mp.membresia_id', $membresias->pluck('id')->all())
                ->where('v.estado', '!=', 'ANULADA')
                ->orderByDesc('mp.numero_periodo')
                ->orderByDesc('mp.id')
                ->get(['mp.membresia_id', 'mp.numero_periodo', 'mp.fecha_inicio as periodo_inicio', 'mp.fecha_fin as periodo_fin',
                    'v.id as venta_id', 'v.numero as venta_numero', 'v.fecha_venta', 'v.estado as venta_estado'])
                ->unique('membresia_id')
                ->keyBy('membresia_id');
        }

        // La tarifa visible en el POS corresponde a la sede del turno, no
        // al precio histórico de contratación de la membresía.
        $tarifasSede = $this->planesPorSede($sedeId)->keyBy('id');
        $membresias = $membresias->map(function ($m) use ($tarifasSede, $sedeId, $cuentasMembresia, $hoy) {
            $cuenta = $cuentasMembresia->get($m->id);
            $esPase = $m->tipo_producto === 'PASE_DIARIO';
            // Días del pase ya registrados (venta no anulada) en la ventana en que se pueden cargar pases.
            $m->dias_registrados = $esPase ? DB::table('membresias.membresia_periodos as mp')
                ->join('membresias.membresias as mm', 'mm.id', '=', 'mp.membresia_id')
                ->join('ventas.ventas as vv', 'vv.id', '=', 'mp.venta_id')
                ->where('mm.deportista_id', $m->cliente_id)->where('mm.plan_id', $m->plan_id)
                ->where('vv.estado', '!=', 'ANULADA')
                ->whereDate('mp.fecha_inicio', '>=', now('America/Guayaquil')->subDays(self::DIAS_ATRAS_PASE)->toDateString())
                ->orderBy('mp.fecha_inicio')->pluck('mp.fecha_inicio')->map(fn ($f) => substr((string) $f, 0, 10))->values() : [];
            $m->venta_id = $cuenta?->venta_id;
            $m->venta_estado = $cuenta?->venta_estado;
            // Datos para explicar en la tarjeta qué se facturó, cuándo y qué sigue.
            $m->venta_numero = $cuenta?->venta_numero;
            $m->venta_fecha = $cuenta?->fecha_venta;
            $m->periodo_numero = $cuenta?->numero_periodo;
            $m->periodo_inicio = $cuenta?->periodo_inicio;
            $m->periodo_fin = $cuenta?->periodo_fin;
            $m->proxima_cuota = $esPase ? null : DB::table('membresias.membresia_cuotas')
                ->where('membresia_id', $m->id)->where('estado', 'PROGRAMADA')
                ->orderBy('numero_cuota')->first(['numero_cuota', 'fecha_programada_emision', 'fecha_vencimiento', 'monto']);
            $paseCerrado = $esPase && in_array($m->estado, self::ESTADOS_PASE_CERRADO, true);
            $usoConVenta = $esPase && $cuenta && substr((string) $cuenta->periodo_inicio, 0, 10) >= $hoy;
            $usoPropuesto = max(substr((string) $m->fecha_inicio, 0, 10), $hoy);
            $fueraVigencia = $esPase && ! $paseCerrado && ! $usoConVenta ? $this->motivoVigenciaPase($m, $usoPropuesto, $hoy) : null;
            $m->cobro_disponible = $esPase ? ! $paseCerrado && ! $usoConVenta && ! $fueraVigencia : $cuenta === null;
            $m->fecha_uso_pase = $esPase && ! $paseCerrado && ! $fueraVigencia ? $usoPropuesto : null;
            $m->motivo_bloqueo = match (true) {
                $paseCerrado && $m->estado === 'CONGELADA' => 'Pase congelado: reactívalo desde Membresías para venderlo.',
                $paseCerrado => 'Pase cerrado: ya no se puede vender. Asígnalo de nuevo desde Membresías.',
                $usoConVenta && $cuenta->venta_estado === 'PAGADA' => 'El pase de esta fecha ya está pagado.',
                $usoConVenta => 'La venta de esta fecha está pendiente: cóbrala desde Cuentas abiertas.',
                default => $fueraVigencia,
            };
            $m->precio = $m->modalidad_id
                ? $this->precioModalidadSede((int) $m->modalidad_id, $sedeId)
                : ($tarifasSede->get($m->plan_id)?->precio ?? $m->precio);
            return $m;
        });

        $productos = collect();
        if (Schema::connection('pgsql')->hasTable('inventario.productos')) {
            $productosQuery = $this->productosVendibles($sedeId)
                ->leftJoin('inventario.categorias_producto as cp', 'cp.id', '=', 'p.categoria_id');

            $columnasProductos = [
                'p.id',
                'p.codigo',
                'p.nombre',
                'p.descripcion',
                'p.categoria_id',
                'cp.nombre as categoria',
                'p.precio_venta as precio_base',
                'p.controla_stock',
            ];

            $columnasProductos[] = Schema::connection('pgsql')->hasColumn('inventario.productos', 'imagen_url')
                ? 'p.imagen_url'
                : DB::raw('NULL::text as imagen_url');

            $columnasProductos[] = Schema::connection('pgsql')->hasColumn('inventario.productos', 'maneja_lotes')
                ? 'p.maneja_lotes'
                : DB::raw('false as maneja_lotes');

            $columnasProductos[] = 'ps.precio';
            $columnasProductos[] = DB::raw('COALESCE(ss.stock_actual, 0) as stock_actual');
            $columnasProductos[] = DB::raw('COALESCE(ss.stock_minimo, 0) as stock_minimo');

            $productos = $productosQuery
                ->select($columnasProductos)
                ->orderBy('p.nombre')
                ->get();
        }

        // Explica en caja por qué no aparece una membresía que el cliente sí tiene en otra sede.
        $hoyOtras = now()->toDateString();
        $otrasSedes = DB::table('membresias.membresias as m')
            ->join('membresias.planes as p', 'p.id', '=', 'm.plan_id')
            ->whereNotExists(function ($query) use ($sedeId): void {
                $query->selectRaw('1')->from('membresias.membresia_sedes as ms')
                    ->whereColumn('ms.membresia_id', 'm.id')
                    ->where('ms.sede_id', $sedeId)->where('ms.activo', true);
            })
            ->where('m.estado', '!=', 'CANCELADA')
            ->where(function ($query) use ($hoyOtras): void {
                $query->where('p.tipo_producto', 'PASE_DIARIO')->orWhere(function ($regular) use ($hoyOtras): void {
                    $regular->where('m.estado', '!=', 'VENCIDA')
                        ->whereRaw("(m.fecha_fin IS NULL OR m.fecha_fin + (COALESCE(m.dias_gracia, 0) * INTERVAL '1 day') >= ?)", [$hoyOtras]);
                });
            })
            ->orderBy('p.nombre')
            ->get([
                'm.id', 'm.deportista_id as cliente_id', 'm.codigo_contrato as codigo', 'm.vigencia_fin',
                'p.nombre', 'p.tipo_producto',
                DB::raw("(SELECT string_agg(s.nombre, ', ' ORDER BY s.nombre) FROM membresias.membresia_sedes ms JOIN institucional.sedes s ON s.id_sede = ms.sede_id WHERE ms.membresia_id = m.id AND ms.activo) as sedes"),
            ]);

        return [
            'turno' => $turno,
            'clientes' => $clientes,
            'servicios' => $servicios,
            'planes' => $planes,
            'membresias' => $membresias,
            'membresias_otras_sedes' => $otrasSedes,
            'productos' => $productos,
        ];
    }

    /** Días hacia atrás que se puede registrar el uso de un pase diario al cobrarlo. */
    public const DIAS_ATRAS_PASE = 30;

    public function cotizarBeneficio(int $usuarioId, int $clienteId, int $planId, ?int $membresiaId = null, ?string $fechaUso = null): array
    {
        $turno = $this->turnos->turnoAbiertoUsuario($usuarioId);
        if (! $turno) {
            throw ValidationException::withMessages(['turno_caja_id' => 'Abre un turno de caja para cotizar.']);
        }
        if (! DB::table('clientes.deportistas')->where('id', $clienteId)->where('estado', 'ACTIVO')->exists()) {
            throw ValidationException::withMessages(['cliente_id' => 'Selecciona un deportista activo.']);
        }
        $plan = DB::table('membresias.planes')->where('id', $planId)->where('activo', true)->first();
        if (! $plan) {
            throw ValidationException::withMessages(['plan_id' => 'El plan no está activo.']);
        }
        $modalidadId = null;
        $fechaCotizacion = now('America/Guayaquil')->toDateString();
        if ($membresiaId) {
            $m = DB::table('membresias.membresias')->where('id', $membresiaId)
                ->where('deportista_id', $clienteId)->where('plan_id', $planId)
                ->whereExists(function ($query) use ($turno): void {
                    $query->selectRaw('1')->from('membresias.membresia_sedes as ms')
                        ->whereColumn('ms.membresia_id', 'membresias.membresias.id')
                        ->where('ms.sede_id', $turno->sede_id)->where('ms.activo', true);
                })->first();
            if (! $m) throw ValidationException::withMessages(['membresia_id' => 'Membresía no válida para esta sede.']);
            $modalidadId = $m->modalidad_id;
            if ($plan->tipo_producto === 'PASE_DIARIO') {
                // Una fecha de uso pasada se traslada a hoy al vender el pase.
                $fechaCotizacion = max(substr((string) $m->fecha_inicio, 0, 10), $fechaCotizacion);
            } else {
                // El descuento de una membresía se evalúa en el inicio del período que se cobra.
                $fechaCotizacion = $this->fechaPeriodoContratado((int) $m->id) ?? $fechaCotizacion;
            }
            // Una membresía con contrato se cobra al precio pactado, no a la tarifa del día.
            $precio = ($plan->tipo_producto !== 'PASE_DIARIO' ? $this->precioContratado((int) $m->id) : null)
                ?? ($modalidadId
                    ? $this->precioModalidadSede((int) $modalidadId, (int) $turno->sede_id)
                    : (float) ($this->planesPorSede((int) $turno->sede_id)
                        ->firstWhere('id', $planId)?->precio ?? 0));
        } else {
            if ($plan->tipo_producto !== 'PASE_DIARIO') {
                throw ValidationException::withMessages(['plan_id' => 'La cotización directa solo aplica al Pase Diario.']);
            }
            if ($plan->requiere_entrenador) {
                throw ValidationException::withMessages(['plan_id' => 'El Pase Diario Dirigido requiere asignación de entrenador y horario.']);
            }
            $precio = (float) DB::table('membresias.plan_precios_sede')
                ->where('plan_id', $planId)->where('sede_id', $turno->sede_id)
                ->where('activo', true)->value('precio');
            // Un pase de un día anterior se cotiza con el descuento vigente ese día.
            if ($fechaUso) {
                $fechaCotizacion = $this->validarFechaUsoPase($fechaUso);
                $aviso = $this->avisoPasesRegistrados($clienteId, $planId, [$fechaCotizacion]);
                if ($aviso) {
                    throw ValidationException::withMessages(['fecha_uso' => $aviso]);
                }
            }
        }
        if ($precio <= 0) throw ValidationException::withMessages(['plan_id' => 'Configura una tarifa positiva para esta sede.']);
        $cotizacion = $this->beneficios->resolver($clienteId, $planId, $modalidadId, $fechaCotizacion, $precio, (int) $turno->sede_id);
        $cotizacion['fecha_uso_pase'] = $plan->tipo_producto === 'PASE_DIARIO' ? $fechaCotizacion : null;
        return $cotizacion;
    }

    public function cuentasAbiertas(int $usuarioId): array
    {
        $turno = $this->turnos->turnoAbiertoUsuario($usuarioId);
        $puedeGestionarCartera = $this->alcance->puedeGestionarCartera($usuarioId);

        $query = DB::table('ventas.ventas as v')
            ->leftJoin('clientes.deportistas as d', 'd.id', '=', 'v.cliente_id')
            ->leftJoin('personas.personas as persona', 'persona.id', '=', 'd.persona_id')
            ->leftJoin('seguridad.users as u', 'u.id', '=', 'd.usuario_id')
            ->leftJoin('seguridad.users as generado_por', 'generado_por.id', '=', 'v.usuario_id')
            ->leftJoin('membresias.membresias as m', 'm.id', '=', 'v.membresia_id')
            ->leftJoin('membresias.planes as p', 'p.id', '=', 'm.plan_id')
            ->leftJoin('ventas.cajas as c', 'c.id', '=', 'v.caja_id')
            ->leftJoin('institucional.sedes as s', 's.id_sede', '=', DB::raw('COALESCE(c.sede_id, m.sede_id)'))
            ->whereIn('v.estado', ['PENDIENTE', 'PARCIAL']);

        if ($puedeGestionarCartera) {
            $sedes = $this->alcance->sedesPermitidas($usuarioId, 'maneja_caja');

            if (empty($sedes)) {
                return [];
            }

            $query->where(function ($permitidas) use ($sedes): void {
                $permitidas->whereIn(DB::raw('COALESCE(c.sede_id, m.sede_id)'), $sedes)
                    ->orWhereExists(function ($membresias) use ($sedes): void {
                        $membresias->selectRaw('1')
                            ->from('membresias.membresia_sedes as ms')
                            ->whereColumn('ms.membresia_id', 'v.membresia_id')
                            ->where('ms.activo', true)
                            ->whereIn('ms.sede_id', $sedes);
                    });
            });
        } else {
            if (! $turno) {
                return [];
            }

            $sedeId = (int) $turno->sede_id;

            // Una sola venta pendiente visible desde las sedes autorizadas
            // de su membresía; el pago queda ligado al turno real del cajero.
            $query->where(function ($alcance) use ($sedeId): void {
                $alcance->whereRaw('COALESCE(c.sede_id, m.sede_id) = ?', [$sedeId])
                    ->orWhereExists(function ($membresias) use ($sedeId): void {
                        $membresias->selectRaw('1')
                            ->from('membresias.membresia_sedes as ms')
                            ->whereColumn('ms.membresia_id', 'v.membresia_id')
                            ->where('ms.activo', true)
                            ->where('ms.sede_id', $sedeId);
                    });
            });
        }

        return $query
            ->orderBy('v.fecha_venta')
            ->orderBy('v.id')
            ->get([
                'v.*',
                DB::raw("COALESCE(NULLIF(TRIM(persona.nombre_completo), ''), NULLIF(TRIM(u.name), ''), 'Consumidor final') as cliente_nombre"),
                DB::raw("COALESCE(NULLIF(TRIM(persona.identificacion), ''), NULLIF(TRIM(u.cedula), '')) as cliente_identificacion"),
                DB::raw("CASE WHEN v.generado_por_tipo = 'SISTEMA' THEN 'Sistema' ELSE COALESCE(NULLIF(TRIM(generado_por.name), ''), 'Sistema') END as generado_por_nombre"),
                'd.codigo_deportista',
                'd.persona_id as cliente_persona_id',
                's.nombre as sede_nombre',
                'p.nombre as plan_nombre',
                'p.tipo_producto as plan_tipo_producto',
                'm.codigo_contrato as membresia_codigo',
                DB::raw('(SELECT mp.fecha_inicio FROM membresias.membresia_periodos mp WHERE mp.venta_id = v.id ORDER BY mp.id DESC LIMIT 1) as periodo_fecha_inicio'),
                DB::raw('(SELECT mp.fecha_fin FROM membresias.membresia_periodos mp WHERE mp.venta_id = v.id ORDER BY mp.id DESC LIMIT 1) as periodo_fecha_fin'),
                // Congelación de tiempo dentro del período cobrado: la deuda no cambia, pero el mes se corre.
                DB::raw("(SELECT json_build_object('inicio', s.fecha_inicio, 'fin', COALESCE(s.fecha_fin_real, s.fecha_fin_prevista),
                    'estado', s.estado, 'vence', s.fecha_fin_ajustada)::text
                    FROM membresias.membresia_suspensiones s JOIN membresias.membresia_periodos mp ON mp.venta_id = v.id
                    WHERE s.membresia_id = v.membresia_id AND s.tipo = 'TIEMPO' AND s.estado IN ('PROGRAMADA','VIGENTE','FINALIZADA')
                      AND s.fecha_inicio <= mp.fecha_fin AND COALESCE(s.fecha_fin_real, s.fecha_fin_prevista) >= mp.fecha_inicio
                    ORDER BY s.id DESC LIMIT 1) as congelacion"),
                DB::raw('(v.total - COALESCE((SELECT SUM(pg.monto) FROM ventas.pagos pg WHERE pg.venta_id = v.id AND pg.estado = \'CONFIRMADO\'), 0)) as saldo_pendiente'),
            ])
            ->map(fn ($venta) => $this->conResponsablePago((array) $venta))
            ->all();
    }

    /**
     * Quién paga cada cuenta. Si el cliente tiene un tutor vigente marcado como
     * responsable de pago, la cuenta se cobra a ese tutor; si el cliente es él mismo
     * tutor responsable de otros, su propia cuenta va en el mismo grupo. Sin tutor,
     * la cuenta se cobra sola, como siempre.
     */
    private function conResponsablePago(array $cuenta): array
    {
        $cuenta['responsable_persona_id'] = null;
        $cuenta['responsable_nombre'] = null;
        $cuenta['responsable_identificacion'] = null;
        $cuenta['responsable_es_titular'] = false;

        $responsable = $this->responsablePagoDe((int) ($cuenta['cliente_id'] ?? 0), (int) ($cuenta['cliente_persona_id'] ?? 0));
        if ($responsable) {
            $cuenta['responsable_persona_id'] = (int) $responsable->persona_id;
            $cuenta['responsable_nombre'] = $responsable->nombre;
            $cuenta['responsable_identificacion'] = $responsable->identificacion;
            $cuenta['responsable_es_titular'] = (int) $responsable->persona_id === (int) ($cuenta['cliente_persona_id'] ?? 0);
        }

        return $cuenta;
    }

    /** @var array<string, ?object> */
    private array $cacheResponsables = [];

    private function responsablePagoDe(int $deportistaId, int $personaId): ?object
    {
        $clave = $deportistaId . ':' . $personaId;
        if (array_key_exists($clave, $this->cacheResponsables)) {
            return $this->cacheResponsables[$clave];
        }

        $columnas = ['p.id as persona_id', DB::raw("TRIM(p.nombre_completo) as nombre"), 'p.identificacion'];
        $tutor = $deportistaId ? DB::table('clientes.deportista_representantes as dr')
            ->join('personas.personas as p', 'p.id', '=', 'dr.representante_persona_id')
            ->where('dr.deportista_id', $deportistaId)
            ->where('dr.activo', true)
            ->where('dr.responsable_pago', true)
            ->orderByDesc('dr.es_principal')
            ->orderBy('dr.id')
            ->first($columnas) : null;

        if (! $tutor && $personaId) {
            $pagaPorOtros = DB::table('clientes.deportista_representantes')
                ->where('representante_persona_id', $personaId)
                ->where('activo', true)
                ->where('responsable_pago', true)
                ->exists();
            $tutor = $pagaPorOtros
                ? DB::table('personas.personas as p')->where('p.id', $personaId)->first($columnas)
                : null;
        }

        return $this->cacheResponsables[$clave] = $tutor;
    }

    /**
     * Cobro de un tutor: un solo pago (con uno o varios métodos) que se reparte entre
     * las cuentas elegidas, de la más antigua a la más reciente. Cada venta conserva
     * su pago y su membresía; todas comparten el mismo código de cobro y quedan a
     * nombre del tutor que entregó el dinero.
     */
    public function cobrarGrupo(array $datos, int $usuarioId): array
    {
        return DB::transaction(function () use ($datos, $usuarioId): array {
            $turno = $this->turnos->turnoAbiertoUsuario($usuarioId);
            if (! $turno) {
                throw ValidationException::withMessages(['turno_caja_id' => 'Debes abrir un turno de caja antes de cobrar.']);
            }

            $responsableId = (int) $datos['responsable_persona_id'];
            $ventas = DB::table('ventas.ventas as v')
                ->leftJoin('clientes.deportistas as d', 'd.id', '=', 'v.cliente_id')
                ->leftJoin('personas.personas as persona', 'persona.id', '=', 'd.persona_id')
                ->whereIn('v.id', array_map('intval', $datos['venta_ids']))
                ->orderBy('v.fecha_venta')
                ->orderBy('v.id')
                ->lock('FOR UPDATE OF v')
                ->get(['v.*', 'd.persona_id as cliente_persona_id', DB::raw("TRIM(persona.nombre_completo) as cliente_nombre")]);

            if ($ventas->count() !== count(array_unique($datos['venta_ids']))) {
                throw ValidationException::withMessages(['venta_ids' => 'Alguna de las cuentas ya no existe.']);
            }

            // Cobro conjunto: cuentas de distintos clientes (pareja, familia, amigos) pagadas con
            // un solo dinero. No crea vínculos entre ellos; quien paga es uno de los titulares.
            $conjunto = (bool) ($datos['conjunto'] ?? false);
            $responsable = null;
            if ($conjunto) {
                if ($ventas->count() < 2) {
                    throw ValidationException::withMessages(['venta_ids' => 'Elige al menos dos cuentas para un cobro conjunto.']);
                }
                if (! $ventas->contains(fn ($v) => (int) $v->cliente_persona_id === $responsableId)) {
                    throw ValidationException::withMessages(['responsable_persona_id' => 'Quien paga debe ser el titular de una de las cuentas elegidas.']);
                }
                $responsable = DB::table('personas.personas as p')->where('p.id', $responsableId)
                    ->first(['p.id as persona_id', DB::raw('TRIM(p.nombre_completo) as nombre'), 'p.identificacion']);
            }
            foreach ($ventas as $venta) {
                if (! in_array($venta->estado, ['PENDIENTE', 'PARCIAL'], true)) {
                    throw ValidationException::withMessages(['venta_ids' => "La cuenta {$venta->numero} ya no está pendiente de pago."]);
                }
                if (! $conjunto) {
                    $r = $this->responsablePagoDe((int) $venta->cliente_id, (int) $venta->cliente_persona_id);
                    if (! $r || (int) $r->persona_id !== $responsableId) {
                        throw ValidationException::withMessages(['venta_ids' => "La cuenta {$venta->numero} de {$venta->cliente_nombre} no está a cargo de este tutor."]);
                    }
                    $responsable = $r;
                }
                $venta->saldo = round((float) $venta->total - (float) DB::table('ventas.pagos')
                    ->where('venta_id', $venta->id)->where('estado', 'CONFIRMADO')->sum('monto'), 2);
            }

            $saldoTotal = round($ventas->sum('saldo'), 2);
            $pagosEntrada = collect($datos['pagos'])->filter(fn ($p) => (float) ($p['monto'] ?? 0) > 0)->values();
            $montoCobro = round((float) $pagosEntrada->sum(fn ($p) => (float) $p['monto']), 2);
            if ($montoCobro <= 0) {
                throw ValidationException::withMessages(['pagos' => 'Registra al menos un pago mayor que cero.']);
            }
            if ($montoCobro > $saldoTotal + 0.00001) {
                throw ValidationException::withMessages(['pagos' => 'La suma de los pagos supera el saldo de las cuentas elegidas.']);
            }

            $operacionCobroId = 'COBRO-OP-' . now()->format('YmdHis') . '-' . random_int(1000, 9999);
            $codigoCobro = $this->ventas->siguienteCodigoCobro();
            $detalleCuentas = $ventas->map(fn ($v) => "{$v->numero} de {$v->cliente_nombre}")->implode(', ');
            $observacion = mb_substr(trim((string) ($datos['observaciones'] ?? '')) ?: ($conjunto
                ? "Cobro conjunto pagado por {$responsable->nombre}: {$detalleCuentas}."
                : "Cobro agrupado pagado por el tutor {$responsable->nombre}: {$detalleCuentas}."), 0, 1000);

            $pendientes = $ventas->values();
            $indice = 0;
            foreach ($pagosEntrada as $pagoEntrada) {
                $metodo = strtoupper((string) $pagoEntrada['metodo_pago']);
                $restante = round((float) $pagoEntrada['monto'], 2);
                $esEfectivo = $metodo === 'EFECTIVO';
                $recibido = $esEfectivo ? round((float) ($pagoEntrada['efectivo_recibido'] ?? $restante), 2) : null;
                if ($esEfectivo && $recibido < $restante) {
                    throw ValidationException::withMessages(['pagos' => 'El efectivo recibido no puede ser menor al importe cobrado.']);
                }
                $cambio = $esEfectivo ? round($recibido - $restante, 2) : null;

                while ($restante > 0.00001 && $indice < $pendientes->count()) {
                    $venta = $pendientes[$indice];
                    $parte = round(min($restante, $venta->saldo), 2);
                    $restante = round($restante - $parte, 2);
                    $venta->saldo = round($venta->saldo - $parte, 2);
                    // El efectivo entregado y el cambio se anotan una sola vez, en la última parte.
                    $ultimaParte = $restante <= 0.00001;

                    $this->ventas->guardarPago([
                        'venta_id' => (int) $venta->id,
                        'caja_id' => (int) $turno->caja_id,
                        'turno_caja_id' => (int) $turno->id,
                        'operacion_cobro_id' => $operacionCobroId,
                        'codigo_cobro' => $codigoCobro,
                        'pagador_persona_id' => $responsableId,
                        'metodo_pago' => $metodo,
                        'monto' => $parte,
                        'efectivo_recibido' => $esEfectivo ? ($ultimaParte ? round($parte + $cambio, 2) : $parte) : null,
                        'cambio_entregado' => $esEfectivo ? ($ultimaParte ? $cambio : 0) : null,
                        'estado' => 'CONFIRMADO',
                        'referencia' => $pagoEntrada['referencia'] ?? null,
                        ...$this->institucionDelPago($metodo, $pagoEntrada),
                        'observaciones' => $observacion,
                    ], $usuarioId);

                    if ($venta->saldo <= 0.00001) {
                        $this->habilitarMembresiaPagada((int) $venta->id);
                        $indice++;
                    }
                }
            }

            $resultado = DB::table('ventas.ventas as v')
                ->whereIn('v.id', $ventas->pluck('id'))
                ->orderBy('v.fecha_venta')->orderBy('v.id')
                ->get(['v.id', 'v.numero', 'v.estado', 'v.total',
                    DB::raw('(v.total - COALESCE((SELECT SUM(pg.monto) FROM ventas.pagos pg WHERE pg.venta_id = v.id AND pg.estado = \'CONFIRMADO\'), 0)) as saldo_pendiente')]);

            return [
                'codigo_cobro' => $codigoCobro,
                'operacion_cobro_id' => $operacionCobroId,
                'responsable_nombre' => $responsable->nombre,
                'total_cobrado' => $montoCobro,
                'saldo_pendiente' => round((float) $resultado->sum('saldo_pendiente'), 2),
                'ventas' => $resultado,
            ];
        });
    }

    /**
     * Institución de una transferencia o depósito: se guarda su id y su nombre, para que el
     * historial no cambie si luego se renombra. Solo se admiten instituciones activas.
     */
    private function institucionDelPago(string $metodo, array $pago): array
    {
        if (! in_array($metodo, ['TRANSFERENCIA', 'DEPOSITO', 'TARJETA'], true) || empty($pago['institucion_financiera_id'])) {
            return ['institucion_financiera_id' => null, 'banco' => null];
        }
        $institucion = DB::table('configuracion.instituciones_financieras')
            ->where('id', (int) $pago['institucion_financiera_id'])->where('activo', true)->first(['id', 'nombre']);
        if (! $institucion) {
            throw ValidationException::withMessages(['pagos' => 'El banco o cooperativa elegido no está activo.']);
        }

        return ['institucion_financiera_id' => (int) $institucion->id, 'banco' => $institucion->nombre];
    }

    /** Al quedar pagada una venta de membresía, activa la membresía y su período. */
    private function habilitarMembresiaPagada(int $ventaId): void
    {
        $venta = DB::table('ventas.ventas')->where('id', $ventaId)->first();
        if (! $venta || empty($venta->membresia_id)) {
            return;
        }
        $pagado = (float) DB::table('ventas.pagos')->where('venta_id', $ventaId)->where('estado', 'CONFIRMADO')->sum('monto');
        if (round((float) $venta->total - $pagado, 2) > 0) {
            return;
        }

        if ($this->ventas->ventaHabilitaMembresia((int) $venta->membresia_id, (int) $venta->id)) {
            DB::table('membresias.membresias')
                ->where('id', $venta->membresia_id)
                ->where('estado', 'PENDIENTE_PAGO')
                ->update([
                    'estado' => 'ACTIVA',
                    'estado_id' => $this->estados->idPorValor('MEMBRESIA', 'ACTIVA'),
                    'updated_at' => now(),
                ]);
        }

        // Un período cobrado por adelantado sigue PROGRAMADO hasta su inicio:
        // el proceso diario de estados lo activa ese día.
        DB::table('membresias.membresia_periodos')
            ->where('membresia_id', $venta->membresia_id)
            ->where('venta_id', $venta->id)
            ->where('fecha_inicio', '<=', now('America/Guayaquil')->toDateString())
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('membresias.membresias as mc')
                ->where('mc.id', $venta->membresia_id)->where('mc.estado', '!=', 'CANCELADA'))
            ->update(['estado' => 'ACTIVA', 'updated_at' => now()]);
    }

    public function guardar(array $datos, int $usuarioId, ?int $ventaId = null): object
    {
        return DB::transaction(function () use ($datos, $usuarioId, $ventaId): object {
        $turno = $this->turnos->turnoAbiertoUsuario($usuarioId);
        if (! $turno) {
            throw ValidationException::withMessages([
                'turno_caja_id' => 'Debes abrir un turno de caja antes de registrar una venta desde el POS.',
            ]);
        }

        $detallesEntrada = collect($datos['detalles'] ?? [])->values();
        if ($detallesEntrada->isEmpty()) {
            throw ValidationException::withMessages(['detalles' => 'Agrega al menos un ítem a la venta.']);
        }

        $pases = $detallesEntrada->filter(fn ($item) => strtoupper((string) ($item['tipo'] ?? '')) === 'PASE_DIARIO');
        $hoyPase = now('America/Guayaquil')->toDateString();
        // Pases con fecha de uso: varios días y junto a productos en una sola venta de hoy.
        $pasesConFecha = null;
        // Pase diario a consumidor final: venta nueva sin cliente; no crea membresía y se cobra en el acto.
        $pasesConsumidor = null;
        if ($pases->isNotEmpty() && empty($datos['cliente_id']) && ! $ventaId) {
            if (empty($datos['_cobro_inmediato'])) {
                throw ValidationException::withMessages(['detalles' => 'El pase a consumidor final se cobra en el momento: usa «Cobrar».']);
            }
            $pasesConsumidor = $this->prepararPasesConsumidorFinal($pases, $turno);
            $detallesEntrada = $detallesEntrada->reject(fn ($item) => strtoupper((string) ($item['tipo'] ?? '')) === 'PASE_DIARIO')->values();
            if ($detallesEntrada->contains(fn ($item) => strtoupper((string) ($item['tipo'] ?? '')) === 'MEMBRESIA')) {
                throw ValidationException::withMessages(['detalles' => 'Cobra los pases diarios en una venta distinta a la de una membresía.']);
            }
        }
        // También en una cuenta abierta de pases: se le agregan más días.
        if ($pases->isNotEmpty() && ! $pasesConsumidor && ($ventaId || $detallesEntrada->count() !== 1
            || $pases->contains(fn ($p) => ! empty($p['fecha_uso'])))) {
            $clientePases = (int) ($datos['cliente_id'] ?? 0)
                ?: (int) ($ventaId ? DB::table('ventas.ventas')->where('id', $ventaId)->value('cliente_id') : 0);
            $pasesConFecha = $this->prepararPasesConFecha($pases, $clientePases, $turno, $usuarioId);
            $datos['membresia_id'] = $pasesConFecha['membresia_id'];
            $detallesEntrada = $detallesEntrada->reject(fn ($item) => strtoupper((string) ($item['tipo'] ?? '')) === 'PASE_DIARIO')->values();
            // Solo se mezclan con días ya cargados del mismo pase, nunca con otra membresía.
            if ($detallesEntrada->contains(fn ($item) => strtoupper((string) ($item['tipo'] ?? '')) === 'MEMBRESIA'
                && (int) ($item['membresia_id'] ?? 0) !== (int) $pasesConFecha['membresia_id'])) {
                throw ValidationException::withMessages(['detalles' => 'Cobra los pases diarios en una venta distinta a la de una membresía.']);
            }
            if ($ventaId && (int) (DB::table('ventas.ventas')->where('id', $ventaId)->value('membresia_id') ?? 0) !== (int) $pasesConFecha['membresia_id']) {
                throw ValidationException::withMessages(['detalles' => 'Esta cuenta no es de pases diarios: crea una venta nueva para el pase.']);
            }
        }
        if ($pases->isNotEmpty() && ! $pasesConFecha && ! $pasesConsumidor) {
            if ($ventaId || $detallesEntrada->count() !== 1 || $pases->count() !== 1 || (float) ($pases->first()['cantidad'] ?? 0) !== 1.0) {
                throw ValidationException::withMessages(['detalles' => 'El Pase Diario se registra como una venta individual de una unidad.']);
            }
            $clienteId = (int) ($datos['cliente_id'] ?? 0);
            $planId = (int) ($pases->first()['referencia_id'] ?? 0);
            $cotizacion = $this->cotizarBeneficio($usuarioId, $clienteId, $planId);
            $turnoSede = $this->turnos->turnoAbiertoUsuario($usuarioId);
            $hoy = now('America/Guayaquil')->toDateString();
            // Impide duplicar un acceso del mismo plan/sede/fecha, aun con varias cajas.
            DB::table('clientes.deportistas')->where('id', $clienteId)->lockForUpdate()->first();
            $yaExiste = DB::table('membresias.membresias')
                ->where('deportista_id', $clienteId)->where('plan_id', $planId)
                ->where('sede_id', $turnoSede->sede_id)->whereDate('fecha_inicio', $hoy)
                ->whereNotIn('estado', ['CANCELADA', 'VENCIDA'])->exists();
            if ($yaExiste) {
                throw ValidationException::withMessages(['plan_id' => 'Este deportista ya tiene un pase del mismo tipo para hoy en esta sede.']);
            }
            $nueva = $this->membresias->crear([
                'deportista_id' => $clienteId, 'plan_id' => $planId,
                'sede_id' => (int) $turnoSede->sede_id,
                'sedes_habilitadas' => [(int) $turnoSede->sede_id],
                'fecha_inicio' => $hoy, 'renovacion_automatica' => false,
            ]);
            $datos['membresia_id'] = (int) $nueva->id;
            $detallesEntrada = collect([[
                'tipo' => 'MEMBRESIA', 'membresia_id' => (int) $nueva->id,
                'cantidad' => 1, 'referencia_id' => $planId,
            ]]);
        }

        $membresiaId = $datos['membresia_id']
            ?? $detallesEntrada->pluck('membresia_id')->filter()->first();

        if (! $membresiaId && $ventaId) {
            $membresiaId = DB::table('ventas.ventas')
                ->where('id', $ventaId)
                ->value('membresia_id');

            if ($membresiaId) {
                $datos['membresia_id'] = (int) $membresiaId;
                $detallesEntrada = $detallesEntrada->map(function (array $item) use ($membresiaId): array {
                    if (strtoupper((string) ($item['tipo'] ?? '')) === 'MEMBRESIA' && empty($item['membresia_id'])) {
                        $item['membresia_id'] = (int) $membresiaId;
                    }

                    return $item;
                })->values();
            }
        }

        if ($membresiaId && ! $pasesConFecha) {
            $membresia = DB::table('membresias.membresias')
                ->where('id', $membresiaId)
                ->first();

            if (! $membresia) {
                throw ValidationException::withMessages(['membresia_id' => 'La membresía seleccionada no existe.']);
            }

            if (! empty($datos['cliente_id']) && (int) $membresia->deportista_id !== (int) $datos['cliente_id']) {
                throw ValidationException::withMessages(['membresia_id' => 'La membresía no pertenece al cliente seleccionado.']);
            }

            $accesoSede = DB::table('membresias.membresia_sedes')
                ->where('membresia_id', $membresiaId)
                ->where('sede_id', $turno->sede_id)->where('activo', true)->exists();
            if (! $accesoSede) {
                throw ValidationException::withMessages(['membresia_id' => 'La membresía no habilita el acceso a esta sede.']);
            }

            $esPase = DB::table('membresias.planes')->where('id', $membresia->plan_id)
                ->value('tipo_producto') === 'PASE_DIARIO';
            $estadosNoVigentes = $esPase ? ['CANCELADA'] : ['CANCELADA', 'VENCIDA'];
            if (in_array(strtoupper((string) $membresia->estado), $estadosNoVigentes, true)) {
                throw ValidationException::withMessages(['membresia_id' => 'La membresía ya no está vigente.']);
            }
            if (! $ventaId && strtoupper((string) $membresia->estado) === 'CONGELADA') {
                throw ValidationException::withMessages(['membresia_id' => 'La membresía está congelada.']);
            }

            if ($esPase && ! $ventaId) {
                $this->prepararUsoPase((int) $membresiaId, (int) $turno->sede_id);
            }
            // Una cuenta del pase actual atendida en otra sede cambia su tarifa y su acceso.
            if ($esPase && (! $ventaId || $this->ventas->ventaHabilitaMembresia((int) $membresiaId, $ventaId))) {
                $this->fijarSedePase((int) $membresiaId, (int) $turno->sede_id);
            }

            $ventaPendiente = ! $esPase && DB::table('ventas.ventas')
                ->where('membresia_id', $membresiaId)
                ->whereIn('estado', ['PENDIENTE', 'PARCIAL'])
                ->exists();

            if ($ventaPendiente && ! $ventaId) {
                throw ValidationException::withMessages([
                    'membresia_id' => 'Esta membresía ya tiene una venta pendiente. Abre la cuenta existente para cobrarla.',
                ]);
            }

            $datos['membresia_id'] = (int) $membresiaId;
        }

        $detalles = $this->resolverDetalles($detallesEntrada, (int) $turno->sede_id, $ventaId);
        if ($pasesConFecha) {
            $detalles = collect($pasesConFecha['lineas'])->concat($detalles)->values();
        }
        if ($pasesConsumidor) {
            $detalles = collect($pasesConsumidor)->map(fn ($p) => $p['linea'])->concat($detalles)->values();
        }
        $subtotal = round((float) $detalles->sum('total_linea'), 2);
        $descuento = round((float) ($datos['descuento'] ?? 0), 2);
        $beneficioAplicado = null;
        if ($ventaId) {
            // Una cuenta ya creada mantiene su descuento original, incluso si el beneficio cambia;
            // los días de pase agregados suman el descuento vigente en su día.
            $descuento = (float) DB::table('ventas.ventas')->where('id', $ventaId)->value('descuento')
                + ($pasesConFecha ? round((float) $pasesConFecha['descuento'], 2) : 0);
        } elseif ($pasesConFecha) {
            // Cada pase lleva el descuento vigente en su día de uso; los productos no tienen descuento.
            $descuento = round((float) $pasesConFecha['descuento'], 2);
        } elseif ($pasesConsumidor) {
            // Consumidor final: sin beneficios de cliente; se cobra la tarifa de la sede.
            $descuento = 0.0;
        } elseif ($membresiaId) {
            $m = DB::table('membresias.membresias')->where('id', $membresiaId)->first();
            $beneficioAplicado = $this->beneficios->resolver(
                (int) $m->deportista_id, (int) $m->plan_id,
                $m->modalidad_id ? (int) $m->modalidad_id : null,
                DB::table('membresias.planes')->where('id', $m->plan_id)->value('tipo_producto') === 'PASE_DIARIO'
                    ? substr((string) $m->fecha_inicio, 0, 10)
                    : ($this->fechaPeriodoContratado((int) $m->id) ?? now('America/Guayaquil')->toDateString()),
                $subtotal,
                (int) $turno->sede_id
            );
            // El descuento contractual procede únicamente del beneficio autorizado.
            $descuento = (float) $beneficioAplicado['importe_descuento'];
        }
        $impuesto = round((float) ($datos['impuesto'] ?? 0), 2);

        if ($descuento > $subtotal) {
            throw ValidationException::withMessages(['descuento' => 'El descuento no puede superar el subtotal de la venta.']);
        }

        $total = round($subtotal - $descuento + $impuesto, 2);
        if ($total <= 0) {
            throw ValidationException::withMessages(['total' => 'El total de la venta debe ser mayor que cero.']);
        }

        return DB::transaction(function () use ($datos, $detalles, $subtotal, $descuento, $impuesto, $total, $usuarioId, $turno, $ventaId, $membresiaId, $beneficioAplicado, $pases, $pasesConFecha, $pasesConsumidor): object {
            $ventaExistente = $ventaId ? DB::table('ventas.ventas')->where('id', $ventaId)->lockForUpdate()->first() : null;
            if ($ventaId && ! $ventaExistente) {
                throw ValidationException::withMessages(['venta_id' => 'La cuenta pendiente no existe.']);
            }
            if ($ventaExistente && ! in_array(strtoupper((string) $ventaExistente->estado), ['PENDIENTE', 'PARCIAL'], true)) {
                throw ValidationException::withMessages(['venta_id' => 'Solo se pueden modificar cuentas pendientes o parciales.']);
            }
            $primero = $detalles->first();
            $venta = $this->ventas->guardarVenta([
                'cliente_id' => $datos['cliente_id'] ?? null,
                'membresia_id' => $datos['membresia_id'] ?? $ventaExistente?->membresia_id,
                'caja_id' => (int) $turno->caja_id,
                'turno_caja_id' => (int) $turno->id,
                'tipo_venta' => $ventaExistente?->tipo_venta ?? (
                    $pases->isNotEmpty() || ($membresiaId && DB::table('membresias.membresias as m')
                        ->join('membresias.planes as pl', 'pl.id', '=', 'm.plan_id')
                        ->where('m.id', $membresiaId)->where('pl.tipo_producto', 'PASE_DIARIO')->exists())
                    ? 'SERVICIO' : $this->tipoVentaGeneral($detalles->all())
                ),
                'origen_tipo' => $ventaExistente?->origen_tipo ?? ($membresiaId ? 'MEMBRESIA_CAJA' : 'POS'),
                'origen_id' => $ventaExistente?->origen_id ?? ($membresiaId ? (int) $membresiaId : null),
                'generado_por_tipo' => $ventaExistente?->generado_por_tipo ?? 'USUARIO',
                'concepto' => $ventaExistente?->concepto ?? $this->conceptoGeneral($detalles->all()),
                'subtotal' => $subtotal,
                'descuento' => $descuento,
                'impuesto' => $impuesto,
                'total' => $total,
                'estado' => $ventaExistente?->estado ?? 'PENDIENTE',
                'observaciones' => $datos['observaciones'] ?? null,
                'detalle' => [
                    'producto_id' => $primero['producto_id'] ?? null,
                    'descripcion' => $primero['descripcion'],
                    'cantidad' => $primero['cantidad'],
                    'precio_unitario' => $primero['precio_unitario'],
                    'total_linea' => $primero['total_linea'],
                ],
            ], $ventaId, $usuarioId);

            if ($pasesConFecha) {
                $this->registrarPeriodosPases($pasesConFecha, (int) $venta->id);
            }

            if (! empty($venta->membresia_id)) {
                $periodoId = DB::table('membresias.membresia_periodos')
                    ->where('membresia_id', $venta->membresia_id)
                    ->orderByDesc('numero_periodo')
                    ->value('id');

                if ($periodoId) {
                    DB::table('membresias.membresia_periodos')
                        ->where('id', $periodoId)
                        ->whereNull('venta_id')
                        ->update([
                            'venta_id' => $venta->id,
                            'updated_at' => now(),
                        ]);
                }
            }

            if ($beneficioAplicado && $venta->membresia_id) {
                DB::table('membresias.membresia_periodos')
                    ->where('membresia_id', $venta->membresia_id)
                    ->where('venta_id', $venta->id)
                    ->update([
                        'descuento_id' => $beneficioAplicado['descuento_id'],
                        'descuento_importe' => $beneficioAplicado['importe_descuento'],
                        'updated_at' => now(),
                    ]);
            }

            DB::table('ventas.venta_detalles')->where('venta_id', $venta->id)->delete();
            $ahora = now();
            DB::table('ventas.venta_detalles')->insert($detalles->map(fn ($item) => [
                'venta_id' => $venta->id,
                'producto_id' => $item['producto_id'] ?? null,
                'tipo_item' => $item['tipo'] ?? null,
                'referencia_id' => $item['referencia_id'] ?? null,
                'descripcion' => $item['descripcion'],
                'cantidad' => round((float) $item['cantidad'], 2),
                'precio_unitario' => round((float) $item['precio_unitario'], 2),
                'total_linea' => round((float) $item['total_linea'], 2),
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ])->all());

            if ($pasesConsumidor) {
                DB::table('ventas.pases_consumidor_final')->insert(collect($pasesConsumidor)->map(fn ($p) => [
                    'venta_id' => $venta->id, 'plan_id' => $p['plan_id'], 'sede_id' => $p['sede_id'],
                    'fecha_uso' => $p['fecha_uso'], 'codigo' => $p['codigo'], 'precio' => $p['linea']['precio_unitario'],
                    'created_by' => $usuarioId, 'created_at' => $ahora, 'updated_at' => $ahora,
                ])->all());
            }

            // Reserva el stock desde que la cuenta se guarda; al editarla se ajusta la diferencia.
            $this->ventas->sincronizarInventarioVenta((int) $venta->id, $usuarioId);

            $venta->detalles = DB::table('ventas.venta_detalles')
                ->where('venta_id', $venta->id)
                ->orderBy('id')
                ->get();

            return $venta;
        });
        });
    }

    /**
     * Cobra el saldo de una cuenta abierta tal como está, sin editar sus líneas.
     * Arma el mismo detalle que envía la web al abrir la cuenta (la línea de la
     * membresía queda ligada a su contrato) y usa el cobro normal del POS, con
     * todas sus reglas: turno propio abierto, sede, saldo y comprobante único.
     */
    public function cobrarSaldoCuenta(int $ventaId, array $pagos, int $usuarioId, ?string $observaciones = null): object
    {
        $venta = $this->ventas->detalleVenta($ventaId, $usuarioId);
        if (! in_array(strtoupper((string) $venta->estado), ['PENDIENTE', 'PARCIAL'], true)) {
            throw ValidationException::withMessages(['venta_id' => 'Esta cuenta ya no está pendiente de cobro.']);
        }

        $detalles = collect($venta->detalles ?? [])->values()->map(function ($fila, int $indice) use ($venta): array {
            $contractual = (bool) $venta->membresia_id && (
                strtoupper((string) ($fila->tipo_item ?? '')) === 'MEMBRESIA' || (! ($fila->tipo_item ?? null) && $indice === 0)
            );

            return [
                'tipo' => strtoupper((string) ($fila->tipo_item ?: ($contractual ? 'MEMBRESIA' : 'OTRO'))),
                'referencia_id' => $fila->referencia_id ?: ($contractual ? $venta->membresia_plan_id : null),
                'membresia_id' => $contractual ? $venta->membresia_id : null,
                'producto_id' => $fila->producto_id ?: null,
                'descripcion' => $fila->descripcion,
                'cantidad' => (float) $fila->cantidad,
                'precio_unitario' => (float) $fila->precio_unitario,
                'total_linea' => (float) $fila->total_linea,
            ];
        })->all();
        if (! $detalles) {
            throw ValidationException::withMessages(['venta_id' => 'La cuenta no tiene líneas para cobrar.']);
        }

        return $this->cobrar([
            'cliente_id' => $venta->cliente_id,
            'membresia_id' => $venta->membresia_id,
            'descuento' => (float) $venta->descuento,
            'impuesto' => (float) $venta->impuesto,
            'observaciones' => $observaciones ?: $venta->observaciones,
            'pagos' => $pagos,
            'detalles' => $detalles,
        ], $usuarioId, $ventaId);
    }

    public function cobrar(array $datos, int $usuarioId, ?int $ventaId = null): object
    {
        return DB::transaction(function () use ($datos, $usuarioId, $ventaId): object {
            $turno = $this->turnos->turnoAbiertoUsuario($usuarioId);
            if (! $turno) {
                throw ValidationException::withMessages([
                    'turno_caja_id' => 'Debes abrir un turno de caja antes de cobrar una venta.',
                ]);
            }

            $venta = $this->cuentaDePaseCancelado($datos, $turno, $ventaId)
                ?? $this->guardar(['_cobro_inmediato' => true] + $datos, $usuarioId, $ventaId);
            $pagadoActual = (float) DB::table('ventas.pagos')
                ->where('venta_id', $venta->id)
                ->where('estado', 'CONFIRMADO')
                ->sum('monto');
            $saldo = round((float) $venta->total - $pagadoActual, 2);
            if ($saldo <= 0) {
                throw ValidationException::withMessages(['venta_id' => 'La cuenta ya no tiene saldo pendiente.']);
            }

            $pagosEntrada = collect($datos['pagos'] ?? [])->filter(fn ($pago) => (float) ($pago['monto'] ?? 0) > 0)->values();

            if ($pagosEntrada->isEmpty()) {
                $pagosEntrada = collect([[
                    'metodo_pago' => $datos['metodo_pago'] ?? 'EFECTIVO',
                    'monto' => $saldo,
                    'referencia' => $datos['referencia_pago'] ?? null,
                    'observaciones' => $datos['observaciones_pago'] ?? 'Cobro registrado desde POS.',
                ]]);
            }

            $montoCobro = round((float) $pagosEntrada->sum(fn ($pago) => (float) ($pago['monto'] ?? 0)), 2);
            if ($montoCobro <= 0) {
                throw ValidationException::withMessages(['pagos' => 'Registra al menos un pago mayor que cero.']);
            }
            if ($montoCobro > $saldo + 0.00001) {
                throw ValidationException::withMessages(['pagos' => 'La suma de los pagos supera el saldo pendiente de la venta.']);
            }

            $operacionCobroId = 'COBRO-OP-' . now()->format('YmdHis') . '-' . random_int(1000, 9999);
            $codigoCobro = $this->ventas->siguienteCodigoCobro();

            $pagos = collect();
            foreach ($pagosEntrada as $pagoEntrada) {
                $metodo = strtoupper((string) $pagoEntrada['metodo_pago']);
                $monto = round((float) $pagoEntrada['monto'], 2);
                $esEfectivo = $metodo === 'EFECTIVO';

                // El monto es el ingreso neto de la venta. El dinero entregado y
                // el cambio son datos de trazabilidad, no ingresos adicionales.
                if ($esEfectivo) {
                    $recibido = round((float) ($pagoEntrada['efectivo_recibido'] ?? $monto), 2);
                    if ($recibido < $monto) {
                        throw ValidationException::withMessages([
                            'pagos' => 'El efectivo recibido no puede ser menor al importe cobrado.',
                        ]);
                    }
                    $cambio = round($recibido - $monto, 2);
                    if (array_key_exists('cambio_entregado', $pagoEntrada)
                        && $pagoEntrada['cambio_entregado'] !== null
                        && abs(round((float) $pagoEntrada['cambio_entregado'], 2) - $cambio) > 0.001) {
                        throw ValidationException::withMessages([
                            'pagos' => 'El cambio enviado no coincide con el efectivo recibido y el importe cobrado.',
                        ]);
                    }
                } else {
                    if ((! empty($pagoEntrada['efectivo_recibido'])) || (! empty($pagoEntrada['cambio_entregado']))) {
                        throw ValidationException::withMessages([
                            'pagos' => 'El efectivo recibido y el cambio solo corresponden a pagos en efectivo.',
                        ]);
                    }
                    $recibido = null;
                    $cambio = null;
                }

                $pagos->push($this->ventas->guardarPago([
                    'venta_id' => (int) $venta->id,
                    'caja_id' => (int) $turno->caja_id,
                    'turno_caja_id' => (int) $turno->id,
                    'operacion_cobro_id' => $operacionCobroId,
                    'codigo_cobro' => $codigoCobro,
                    'metodo_pago' => $metodo,
                    'monto' => $monto,
                    'efectivo_recibido' => $recibido,
                    'cambio_entregado' => $cambio,
                    'estado' => 'CONFIRMADO',
                    'referencia' => $pagoEntrada['referencia'] ?? null,
                    ...$this->institucionDelPago($metodo, $pagoEntrada),
                    'observaciones' => $pagoEntrada['observaciones'] ?? 'Cobro registrado desde POS.',
                ], $usuarioId));
            }

            $ventaActualizada = DB::table('ventas.ventas')->where('id', $venta->id)->first();
            $ventaActualizada->detalles = DB::table('ventas.venta_detalles')->where('venta_id', $venta->id)->orderBy('id')->get();
            $ventaActualizada->pagos = DB::table('ventas.pagos')
                ->where('venta_id', $venta->id)
                ->where('estado', 'CONFIRMADO')
                ->orderBy('id')
                ->get();
            $ventaActualizada->pago = $pagos->last();
            $ventaActualizada->saldo_pendiente = max(
                0,
                round((float) $ventaActualizada->total - (float) $ventaActualizada->pagos->sum('monto'), 2)
            );

            $ventaActualizada->pases_consumidor_final = DB::table('ventas.pases_consumidor_final')
                ->where('venta_id', $venta->id)->orderBy('fecha_uso')->orderBy('id')->get(['codigo', 'fecha_uso']);
            if ($ventaActualizada->pases_consumidor_final->isNotEmpty() && $ventaActualizada->saldo_pendiente > 0) {
                throw ValidationException::withMessages(['pagos' => 'El pase a consumidor final se paga completo en el momento.']);
            }

            if ($ventaActualizada->saldo_pendiente <= 0 && ! empty($ventaActualizada->membresia_id)) {
                $this->habilitarMembresiaPagada((int) $ventaActualizada->id);
            }

            $ventaActualizada->comprobante = DB::table('ventas.comprobantes')->where('venta_id', $venta->id)->first();

            return $ventaActualizada;
        });
    }

    /**
     * La deuda de un pase cancelado se cobra tal como quedó: no cambia su tarifa
     * ni su sede, no admite más consumos y pagarla no reactiva el pase.
     */
    private function cuentaDePaseCancelado(array $datos, object $turno, ?int $ventaId): ?object
    {
        if (! $ventaId) {
            return null;
        }

        $membresiaId = DB::table('ventas.ventas as v')
            ->join('membresias.membresias as m', 'm.id', '=', 'v.membresia_id')
            ->join('membresias.planes as p', 'p.id', '=', 'm.plan_id')
            ->where('v.id', $ventaId)
            ->whereIn('v.estado', ['PENDIENTE', 'PARCIAL'])
            ->where('m.estado', 'CANCELADA')
            ->where('p.tipo_producto', 'PASE_DIARIO')
            ->value('m.id');
        if (! $membresiaId) {
            return null;
        }

        $sedeHabilitada = DB::table('membresias.membresia_sedes')
            ->where('membresia_id', $membresiaId)
            ->where('sede_id', $turno->sede_id)->where('activo', true)->exists();
        if (! $sedeHabilitada) {
            throw ValidationException::withMessages(['membresia_id' => 'La membresía no habilita el acceso a esta sede.']);
        }

        $actuales = DB::table('ventas.venta_detalles')->where('venta_id', $ventaId)->get(['cantidad']);
        $entrada = collect($datos['detalles'] ?? []);
        if ($entrada->count() !== $actuales->count()
            || abs((float) $entrada->sum(fn ($item) => (float) ($item['cantidad'] ?? 0)) - (float) $actuales->sum('cantidad')) > 0.001) {
            throw ValidationException::withMessages(['detalles' => 'Esta cuenta es de un pase cancelado: solo se puede cobrar su saldo, sin agregar consumos.']);
        }

        return DB::table('ventas.ventas')->where('id', $ventaId)->lockForUpdate()->first();
    }

    /** Precio pactado del período vigente (el último) de una membresía; null si no tiene. */
    /** Inicio del último período del contrato: la fecha con la que se evalúa su descuento. */
    private function fechaPeriodoContratado(int $membresiaId): ?string
    {
        $fecha = DB::table('membresias.membresia_periodos')->where('membresia_id', $membresiaId)
            ->orderByDesc('numero_periodo')->value('fecha_inicio');
        return $fecha ? substr((string) $fecha, 0, 10) : null;
    }

    private function precioContratado(int $membresiaId): ?float
    {
        $precio = DB::table('membresias.membresia_periodos')->where('membresia_id', $membresiaId)
            ->orderByDesc('numero_periodo')->value('precio');
        return $precio !== null && (float) $precio > 0 ? round((float) $precio, 2) : null;
    }

    private function resolverDetalles($detalles, int $sedeId, ?int $ventaId = null)
    {
        return $detalles->map(function ($item) use ($sedeId, $ventaId): array {
            $tipo = strtoupper((string) ($item['tipo'] ?? ''));
            $cantidad = round((float) ($item['cantidad'] ?? 0), 2);
            if ($cantidad <= 0) {
                throw ValidationException::withMessages(['detalles' => 'La cantidad de cada ítem debe ser mayor que cero.']);
            }

            if ($tipo === 'PRODUCTO') {
                $productoId = (int) ($item['producto_id'] ?? $item['referencia_id'] ?? 0);
                $producto = $this->productosVendibles($sedeId)
                    ->where('p.id', $productoId)
                    ->first(['p.id', 'p.nombre', 'p.controla_stock', 'ps.precio', DB::raw('COALESCE(ss.stock_actual, 0) as stock_actual')]);

                if (! $producto) {
                    throw ValidationException::withMessages(['detalles' => 'El producto no está disponible o no tiene precio configurado para la sede.']);
                }
                // Al editar una cuenta, lo que ella misma ya reservó cuenta como disponible.
                $reservado = $ventaId ? (float) app(\App\Services\Inventario\InventarioServicio::class)->netoVenta((int) $ventaId, $productoId)['total'] : 0.0;
                $disponible = (float) $producto->stock_actual + $reservado;
                if ($producto->controla_stock && $cantidad > $disponible) {
                    throw ValidationException::withMessages(['detalles' => sprintf(
                        'No hay stock suficiente de %s en esta sede: quedan %s.',
                        $producto->nombre,
                        rtrim(rtrim(number_format($disponible, 2, '.', ''), '0'), '.'),
                    )]);
                }

                $precio = round((float) $producto->precio, 2);
                return [
                    'tipo' => 'PRODUCTO',
                    'referencia_id' => (int) $producto->id,
                    'producto_id' => (int) $producto->id,
                    'descripcion' => $producto->nombre,
                    'cantidad' => $cantidad,
                    'precio_unitario' => $precio,
                    'total_linea' => round($precio * $cantidad, 2),
                ];
            }

            if ($tipo === 'SERVICIO') {
                $servicioId = (int) ($item['referencia_id'] ?? 0);
                $servicio = DB::table('servicios.servicios as s')
                    ->join('agenda.horarios_servicio as h', function ($join) use ($sedeId): void {
                        $join->on('h.servicio_id', '=', 's.id')->where('h.sede_id', '=', $sedeId)->where('h.activo', '=', true);
                    })
                    ->join('servicios.servicio_precios_sede as ps', function ($join) use ($sedeId): void {
                        $join->on('ps.servicio_id', '=', 's.id')->where('ps.sede_id', '=', $sedeId)->where('ps.activo', '=', true);
                    })
                    ->where('s.id', $servicioId)
                    ->where('s.activo', true)
                    ->first(['s.id', 's.nombre', 'ps.precio']);

                if (! $servicio) {
                    throw ValidationException::withMessages(['detalles' => 'El servicio no está disponible o no tiene precio configurado para la sede.']);
                }

                $precio = round((float) $servicio->precio, 2);
                return [
                    'tipo' => 'SERVICIO',
                    'referencia_id' => (int) $servicio->id,
                    'producto_id' => null,
                    'descripcion' => $servicio->nombre,
                    'cantidad' => $cantidad,
                    'precio_unitario' => $precio,
                    'total_linea' => round($precio * $cantidad, 2),
                ];
            }

            if ($tipo === 'MEMBRESIA') {
                $membresiaId = (int) ($item['membresia_id'] ?? 0);

                $membresia = DB::table('membresias.membresias as m')
                    ->join('membresias.planes as p', 'p.id', '=', 'm.plan_id')
                    ->leftJoin('membresias.plan_modalidades as pm', 'pm.id', '=', 'm.modalidad_id')
                    ->where('m.id', $membresiaId)
                    ->whereExists(function ($q) use ($sedeId): void {
                        $q->selectRaw('1')->from('membresias.membresia_sedes as ms')
                            ->whereColumn('ms.membresia_id', 'm.id')
                            ->where('ms.sede_id', $sedeId)->where('ms.activo', true);
                    })
                    ->where(function ($q): void {
                        $q->whereNotIn('m.estado', ['CANCELADA', 'VENCIDA'])
                            ->orWhere(function ($pase): void {
                                $pase->where('m.estado', 'VENCIDA')->where('p.tipo_producto', 'PASE_DIARIO');
                            });
                    })
                    ->first([
                        'm.id',
                        'm.plan_id',
                        'm.modalidad_id',
                        'm.codigo_contrato',
                        'm.precio_aplicado',
                        'm.estado',
                        'p.tipo_producto',
                        'p.nombre as plan_nombre',
                        'pm.nombre as modalidad_nombre',
                    ]);

                if (! $membresia) {
                    throw ValidationException::withMessages([
                        'detalles' => 'La membresía seleccionada no está disponible para esta sede.',
                    ]);
                }

                // Cada venta de un pase tiene su propio período: prepararUsoPase
                // ya validó la fecha y una deuda anterior no impide vender ni cobrar.
                $esPase = $membresia->tipo_producto === 'PASE_DIARIO';

                $periodoFacturado = ! $esPase && DB::table('membresias.membresia_periodos as mp')
                    ->join('ventas.ventas as v', 'v.id', '=', 'mp.venta_id')
                    ->where('mp.membresia_id', $membresia->id)
                    ->whereRaw('mp.numero_periodo = (SELECT MAX(mp2.numero_periodo) FROM membresias.membresia_periodos mp2 WHERE mp2.membresia_id = mp.membresia_id)')
                    ->where('v.estado', '!=', 'ANULADA')
                    ->when($ventaId, fn ($q) => $q->where('v.id', '!=', $ventaId))
                    ->exists();
                if ($periodoFacturado) {
                    throw ValidationException::withMessages([
                        'detalles' => 'El período actual ya fue facturado. No se puede volver a cobrar el mismo pase.',
                    ]);
                }

                $ventaPendiente = ! $esPase && DB::table('ventas.ventas')
                    ->where('membresia_id', $membresia->id)
                    ->whereIn('estado', ['PENDIENTE', 'PARCIAL'])
                    ->when($ventaId, fn ($query) => $query->where('id', '!=', $ventaId))
                    ->exists();

                if ($ventaPendiente) {
                    throw ValidationException::withMessages([
                        'detalles' => 'Esta membresía ya tiene otra cuenta pendiente. Ábrela desde Cuentas abiertas.',
                    ]);
                }

                // El período o cuota se cobra al precio del contrato; la tarifa vigente de la sede
                // solo aplica a pases diarios y a contrataciones o renovaciones nuevas.
                $precio = (! $esPase ? $this->precioContratado((int) $membresia->id) : null)
                    ?? ($membresia->modalidad_id
                        ? $this->precioModalidadSede((int) $membresia->modalidad_id, $sedeId)
                        : (float) ($this->planesPorSede($sedeId)->firstWhere('id', $membresia->plan_id)?->precio ?? 0));
                $precio = round($precio, 2);
                if ($precio <= 0) {
                    throw ValidationException::withMessages([
                        'detalles' => 'La membresía seleccionada no tiene un precio aplicado válido.',
                    ]);
                }

                $descripcion = $membresia->plan_nombre
                    . ($membresia->modalidad_nombre ? ' · ' . $membresia->modalidad_nombre : '')
                    . ' · ' . $membresia->codigo_contrato;
                // En una cuenta de pases con fecha de uso se conserva la descripción con el día.
                if ($esPase && $ventaId && str_contains((string) ($item['descripcion'] ?? ''), ' · uso ')) {
                    $descripcion = (string) $item['descripcion'];
                }

                return [
                    'tipo' => 'MEMBRESIA',
                    'referencia_id' => (int) $membresia->plan_id,
                    'membresia_id' => (int) $membresia->id,
                    'producto_id' => null,
                    'descripcion' => $descripcion,
                    'cantidad' => 1,
                    'precio_unitario' => $precio,
                    'total_linea' => $precio,
                ];
            }

            if ($tipo === 'OTRO') {
                $precio = round((float) ($item['precio_unitario'] ?? 0), 2);
                $descripcion = trim((string) ($item['descripcion'] ?? ''));
                if ($precio <= 0 || $descripcion === '') {
                    throw ValidationException::withMessages(['detalles' => 'Completa descripción y precio para los ítems manuales.']);
                }

                return [
                    'tipo' => 'OTRO',
                    'referencia_id' => null,
                    'producto_id' => null,
                    'descripcion' => $descripcion,
                    'cantidad' => $cantidad,
                    'precio_unitario' => $precio,
                    'total_linea' => round($precio * $cantidad, 2),
                ];
            }

            throw ValidationException::withMessages(['detalles' => 'Existe un tipo de ítem no permitido en la venta.']);
        })->values();
    }

    /**
     * Días de uso que el cliente ya tiene registrados (venta no anulada) para este pase, con un
     * texto que dice cuáles son, en qué venta y qué hacer. Null si ninguno está registrado.
     */
    private function avisoPasesRegistrados(int $clienteId, int $planId, array $fechas): ?string
    {
        $registrados = DB::table('membresias.membresia_periodos as mp')
            ->join('membresias.membresias as m', 'm.id', '=', 'mp.membresia_id')
            ->join('ventas.ventas as v', 'v.id', '=', 'mp.venta_id')
            ->where('m.deportista_id', $clienteId)->where('m.plan_id', $planId)
            ->where('v.estado', '!=', 'ANULADA')->whereIn('mp.fecha_inicio', $fechas)
            ->orderBy('mp.fecha_inicio')
            ->get(['mp.fecha_inicio', 'v.numero', 'v.estado']);
        if ($registrados->isEmpty()) {
            return null;
        }
        $dia = fn ($f) => \Illuminate\Support\Carbon::parse($f)->format('d/m/Y');
        $detalle = $registrados->map(fn ($r) => $dia($r->fecha_inicio).' ('.$r->numero.', '
            .($r->estado === 'PAGADA' ? 'cobrado' : 'por cobrar').')')->implode(' y ');
        $varios = $registrados->count() > 1;

        return 'El cliente ya tiene registrado'.($varios ? 's los pases' : ' el pase').' del '.$detalle
            .'. Cambia el día de uso o quita '.($varios ? 'esas líneas' : 'esa línea').' de la venta.';
    }

    /** Fecha de uso válida para un pase: hoy o hasta DIAS_ATRAS_PASE días antes; nunca futura. */
    private function validarFechaUsoPase(string $fecha): string
    {
        $hoy = now('America/Guayaquil')->startOfDay();
        $uso = \Illuminate\Support\Carbon::parse($fecha, 'America/Guayaquil')->startOfDay();
        if ($uso->greaterThan($hoy)) {
            throw ValidationException::withMessages(['fecha_uso' => 'Un pase diario no se vende para días futuros.']);
        }
        if ($uso->lessThan($hoy->copy()->subDays(self::DIAS_ATRAS_PASE))) {
            throw ValidationException::withMessages(['fecha_uso' => 'Solo se registran pases de hasta '.self::DIAS_ATRAS_PASE
                .' días atrás (desde el '.$hoy->copy()->subDays(self::DIAS_ATRAS_PASE)->format('d/m/Y').').']);
        }

        return $uso->toDateString();
    }

    /**
     * Pases diarios a consumidor final: cada línea es un día de uso (hoy o hasta DIAS_ATRAS_PASE
     * días atrás) del mismo pase libre, con la tarifa de la sede y un código propio para el acceso.
     * Se admiten varios pases para el mismo día (varias personas).
     */
    private function prepararPasesConsumidorFinal($pases, object $turno): array
    {
        if ($pases->count() > 20) {
            throw ValidationException::withMessages(['detalles' => 'Registra hasta 20 pases a consumidor final por venta.']);
        }
        $planIds = $pases->map(fn ($p) => (int) ($p['referencia_id'] ?? 0))->unique()->values();
        if ($planIds->count() !== 1) {
            throw ValidationException::withMessages(['detalles' => 'En una venta, los pases diarios deben ser del mismo tipo de pase.']);
        }
        $plan = DB::table('membresias.planes')->where('id', (int) $planIds->first())->where('activo', true)
            ->where('tipo_producto', 'PASE_DIARIO')->first();
        if (! $plan) {
            throw ValidationException::withMessages(['detalles' => 'El pase diario seleccionado no está activo.']);
        }
        if (! ($plan->permite_consumidor_final ?? false)) {
            throw ValidationException::withMessages(['detalles' => "«{$plan->nombre}» no está habilitado para consumidor final: véndelo a un cliente registrado."]);
        }
        $sedeId = (int) $turno->sede_id;
        $precio = round((float) (DB::table('membresias.plan_precios_sede')->where('plan_id', $plan->id)
            ->where('sede_id', $sedeId)->where('activo', true)->value('precio') ?? $plan->precio_base), 2);
        if ($precio <= 0) {
            throw ValidationException::withMessages(['detalles' => 'Configura una tarifa positiva del pase para esta sede.']);
        }

        $hoy = now('America/Guayaquil')->toDateString();
        $codigos = [];
        $resultado = [];
        foreach ($pases as $p) {
            if ((float) ($p['cantidad'] ?? 1) !== 1.0) {
                throw ValidationException::withMessages(['detalles' => 'Cada pase diario es de un día: agrega una línea por cada pase.']);
            }
            $fecha = $this->validarFechaUsoPase((string) ($p['fecha_uso'] ?? $hoy));
            do {
                $codigo = 'PD-'.strtoupper(substr(str_replace(['0', 'O', 'I', '1'], '', bin2hex(random_bytes(8))), 0, 6));
            } while (strlen($codigo) < 9 || in_array($codigo, $codigos, true)
                || DB::table('ventas.pases_consumidor_final')->where('codigo', $codigo)->exists());
            $codigos[] = $codigo;
            $resultado[] = [
                'plan_id' => (int) $plan->id, 'sede_id' => $sedeId, 'fecha_uso' => $fecha, 'codigo' => $codigo,
                'linea' => [
                    'tipo' => 'MEMBRESIA', 'referencia_id' => (int) $plan->id, 'membresia_id' => null, 'producto_id' => null,
                    'descripcion' => $plan->nombre.' · consumidor final · uso '
                        .\Illuminate\Support\Carbon::parse($fecha)->format('d/m/Y').' · '.$codigo,
                    'cantidad' => 1, 'precio_unitario' => $precio, 'total_linea' => $precio,
                ],
            ];
        }

        return $resultado;
    }

    /**
     * Pases diarios con fecha de uso en una venta de hoy (cobro hoy, uso el día indicado).
     * Todos son del mismo pase del cliente; cada día lleva su tarifa de la sede y el descuento
     * vigente ese día. No se repite un día ya vendido. Devuelve las líneas de la venta y lo
     * necesario para registrar un período por día cuando la venta exista.
     */
    private function prepararPasesConFecha($pases, int $clienteId, object $turno, int $usuarioId): array
    {
        if ($clienteId <= 0) {
            throw ValidationException::withMessages(['cliente_id' => 'Selecciona el deportista para vender pases diarios.']);
        }
        $planIds = $pases->map(fn ($p) => (int) ($p['referencia_id'] ?? 0))->unique()->values();
        if ($planIds->count() !== 1) {
            throw ValidationException::withMessages(['detalles' => 'En una venta, los pases diarios deben ser del mismo tipo de pase.']);
        }
        $planId = (int) $planIds->first();
        $plan = DB::table('membresias.planes')->where('id', $planId)->where('activo', true)->where('tipo_producto', 'PASE_DIARIO')->first();
        if (! $plan) {
            throw ValidationException::withMessages(['detalles' => 'El pase diario seleccionado no está activo.']);
        }
        if ($plan->requiere_entrenador) {
            throw ValidationException::withMessages(['detalles' => 'El Pase Diario Dirigido requiere asignación de entrenador y horario.']);
        }
        $sedeId = (int) $turno->sede_id;
        $precio = round((float) DB::table('membresias.plan_precios_sede')->where('plan_id', $planId)
            ->where('sede_id', $sedeId)->where('activo', true)->value('precio'), 2);
        if ($precio <= 0) {
            throw ValidationException::withMessages(['detalles' => 'Configura una tarifa positiva del pase para esta sede.']);
        }

        $hoy = now('America/Guayaquil')->toDateString();
        $fechas = [];
        foreach ($pases as $p) {
            if ((float) ($p['cantidad'] ?? 1) !== 1.0) {
                throw ValidationException::withMessages(['detalles' => 'Cada pase diario es de un día: agrega una línea por cada fecha de uso.']);
            }
            $fecha = $this->validarFechaUsoPase((string) ($p['fecha_uso'] ?? $hoy));
            if (in_array($fecha, $fechas, true)) {
                throw ValidationException::withMessages(['detalles' => 'El pase del '.\Illuminate\Support\Carbon::parse($fecha)->format('d/m/Y').' está repetido en la venta.']);
            }
            $fechas[] = $fecha;
        }
        sort($fechas);

        DB::table('clientes.deportistas')->where('id', $clienteId)->lockForUpdate()->first();
        // Un día ya vendido (venta no anulada) de cualquier pase de este tipo no se vuelve a cobrar.
        $aviso = $this->avisoPasesRegistrados($clienteId, $planId, $fechas);
        if ($aviso) {
            throw ValidationException::withMessages(['detalles' => $aviso]);
        }

        $membresia = DB::table('membresias.membresias')->where('deportista_id', $clienteId)->where('plan_id', $planId)
            ->where('estado', '!=', 'CANCELADA')->orderByDesc('id')->lockForUpdate()->first();
        $periodoReutilizable = null;
        if (! $membresia) {
            $nueva = $this->membresias->crear([
                'deportista_id' => $clienteId, 'plan_id' => $planId, 'sede_id' => $sedeId,
                'sedes_habilitadas' => [$sedeId], 'fecha_inicio' => $fechas[0], 'renovacion_automatica' => false,
            ]);
            $membresia = DB::table('membresias.membresias')->where('id', $nueva->id)->first();
            $periodoReutilizable = DB::table('membresias.membresia_periodos')->where('membresia_id', $membresia->id)->value('id');
        } else {
            foreach ($fechas as $fecha) {
                $motivo = $this->motivoVigenciaPase($membresia, $fecha, $hoy);
                if ($motivo) {
                    throw ValidationException::withMessages(['detalles' => $motivo]);
                }
            }
            if (! DB::table('membresias.membresia_sedes')->where('membresia_id', $membresia->id)->where('sede_id', $sedeId)->exists()) {
                DB::table('membresias.membresia_sedes')->insert(['membresia_id' => $membresia->id, 'sede_id' => $sedeId,
                    'es_principal' => false, 'activo' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('membresias.membresia_sedes')->where('membresia_id', $membresia->id)->where('sede_id', $sedeId)
                ->update(['activo' => true, 'updated_at' => now()]);
        }
        $this->fijarSedePase((int) $membresia->id, $sedeId);

        $dias = [];
        $lineas = [];
        $descuento = 0.0;
        foreach ($fechas as $fecha) {
            $beneficio = $this->beneficios->resolver($clienteId, $planId, null, $fecha, $precio, $sedeId);
            $importe = round((float) ($beneficio['importe_descuento'] ?? 0), 2);
            $descuento += $importe;
            $dias[] = ['fecha' => $fecha, 'precio' => $precio, 'descuento_id' => $beneficio['descuento_id'] ?? null, 'descuento' => $importe];
            $lineas[] = [
                'tipo' => 'MEMBRESIA', 'referencia_id' => $planId, 'membresia_id' => (int) $membresia->id, 'producto_id' => null,
                // Mismo nombre de siempre (plan · contrato) más el día de uso.
                'descripcion' => $plan->nombre.' · '.$membresia->codigo_contrato
                    .' · uso '.\Illuminate\Support\Carbon::parse($fecha)->format('d/m/Y'),
                'cantidad' => 1, 'precio_unitario' => $precio, 'total_linea' => $precio,
            ];
        }

        return ['membresia_id' => (int) $membresia->id, 'periodo_reutilizable' => $periodoReutilizable,
            'dias' => $dias, 'lineas' => $lineas, 'descuento' => $descuento, 'usuario_id' => $usuarioId];
    }

    /** Un período por día de uso, ligado a la venta; el pase queda pendiente de pago hasta cobrarla. */
    private function registrarPeriodosPases(array $pases, int $ventaId): void
    {
        $membresiaId = (int) $pases['membresia_id'];
        $numero = (int) DB::table('membresias.membresia_periodos')->where('membresia_id', $membresiaId)->max('numero_periodo');
        $ahora = now();
        foreach ($pases['dias'] as $i => $dia) {
            $periodo = [
                'fecha_inicio' => $dia['fecha'], 'fecha_fin' => $dia['fecha'], 'precio' => $dia['precio'],
                'estado' => 'PENDIENTE_PAGO', 'venta_id' => $ventaId,
                'descuento_id' => $dia['descuento_id'], 'descuento_importe' => $dia['descuento'],
                'generado_at' => $ahora, 'updated_at' => $ahora,
            ];
            if ($i === 0 && $pases['periodo_reutilizable']) {
                DB::table('membresias.membresia_periodos')->where('id', $pases['periodo_reutilizable'])->update($periodo);
                continue;
            }
            DB::table('membresias.membresia_periodos')->insert($periodo + [
                'membresia_id' => $membresiaId, 'numero_periodo' => ++$numero, 'created_at' => $ahora,
            ]);
        }
        $estado = $this->estados->aplicar(['estado' => 'PENDIENTE_PAGO'], 'MEMBRESIA');
        // El pase da acceso solo en sus días de uso: el acceso exige un período que cubra el día.
        // Sus fechas abarcan todos los días de la venta (también los ya cargados en la cuenta).
        $rango = DB::table('membresias.membresia_periodos')->where('membresia_id', $membresiaId)->where('venta_id', $ventaId)
            ->selectRaw('MIN(fecha_inicio) as desde, MAX(fecha_fin) as hasta')->first();
        DB::table('membresias.membresias')->where('id', $membresiaId)->update([
            'fecha_inicio' => $rango->desde,
            'fecha_fin' => $rango->hasta,
            'estado' => $estado['estado'],
            'estado_id' => $estado['estado_id'] ?? null,
            'updated_at' => $ahora,
        ]);
    }

    /**
     * Deja el pase listo para una nueva venta: su fecha de uso es hoy, o la fecha
     * futura ya asignada. El acceso se habilita solo cuando esa venta se paga.
     */
    private function prepararUsoPase(int $membresiaId, int $sedeId): void
    {
        $membresia = DB::table('membresias.membresias')->where('id', $membresiaId)->lockForUpdate()->first();
        $hoy = now('America/Guayaquil')->toDateString();
        $ultimo = DB::table('membresias.membresia_periodos as mp')
            ->leftJoin('ventas.ventas as v', 'v.id', '=', 'mp.venta_id')
            ->where('mp.membresia_id', $membresiaId)
            ->orderByDesc('mp.numero_periodo')
            ->first(['mp.id', 'mp.numero_periodo', 'mp.fecha_inicio', 'mp.venta_id', 'v.estado as venta_estado']);
        $inicioUltimo = $ultimo ? substr((string) $ultimo->fecha_inicio, 0, 10) : $hoy;
        $conVenta = $ultimo && $ultimo->venta_id && $ultimo->venta_estado !== 'ANULADA';

        if ($conVenta && $inicioUltimo >= $hoy) {
            throw ValidationException::withMessages([
                'membresia_id' => 'Este pase ya tiene una venta para el '
                    . implode('/', array_reverse(explode('-', $inicioUltimo)))
                    . '. Si está pendiente, continúa desde Cuentas abiertas.',
            ]);
        }

        $fechaUso = max($inicioUltimo, $hoy);
        $fueraVigencia = $this->motivoVigenciaPase($membresia, $fechaUso, $hoy);
        if ($fueraVigencia) {
            throw ValidationException::withMessages(['membresia_id' => $fueraVigencia]);
        }
        $estado = $this->estados->aplicar(['estado' => 'PENDIENTE_PAGO'], 'MEMBRESIA');
        $precio = $membresia->modalidad_id
            ? $this->precioModalidadSede((int) $membresia->modalidad_id, $sedeId)
            : (float) ($this->planesPorSede($sedeId)->firstWhere('id', $membresia->plan_id)?->precio ?? 0);
        $periodo = [
            'fecha_inicio' => $fechaUso,
            'fecha_fin' => $fechaUso,
            'precio' => $precio,
            'estado' => 'PENDIENTE_PAGO',
            'venta_id' => null,
            'generado_at' => now(),
            'updated_at' => now(),
        ];

        if ($ultimo && ! $conVenta) {
            DB::table('membresias.membresia_periodos')->where('id', $ultimo->id)->update($periodo);
        } else {
            DB::table('membresias.membresia_periodos')->insert($periodo + [
                'membresia_id' => $membresiaId,
                'numero_periodo' => ((int) ($ultimo?->numero_periodo ?? 0)) + 1,
                'created_at' => now(),
            ]);
        }

        DB::table('membresias.membresias')->where('id', $membresiaId)->update([
            'fecha_inicio' => $fechaUso,
            'fecha_fin' => $fechaUso,
            'estado' => $estado['estado'],
            'estado_id' => $estado['estado_id'] ?? null,
            'updated_at' => now(),
        ]);
    }

    /** Un pase sin vigencia registrada no tiene límite de fechas. */
    private function motivoVigenciaPase(object $membresia, string $fechaUso, string $hoy): ?string
    {
        $inicio = $membresia->vigencia_inicio ? substr((string) $membresia->vigencia_inicio, 0, 10) : null;
        $fin = $membresia->vigencia_fin ? substr((string) $membresia->vigencia_fin, 0, 10) : null;
        $legible = fn (string $fecha) => implode('/', array_reverse(explode('-', $fecha)));

        if ($inicio && $hoy < $inicio) {
            return 'El pase inicia el '.$legible($inicio).'.';
        }
        if ($fin && $fechaUso > $fin) {
            return 'La vigencia terminó el '.$legible($fin).'. Edita la vigencia desde Membresías para venderlo.';
        }

        return null;
    }

    /** El pase da acceso únicamente en la sede de su venta, aunque esté habilitado en varias. */
    private function fijarSedePase(int $membresiaId, int $sedeId): void
    {
        DB::table('membresias.membresias')->where('id', $membresiaId)
            ->update(['sede_id' => $sedeId, 'updated_at' => now()]);
        DB::table('membresias.membresia_sedes')->where('membresia_id', $membresiaId)
            ->update(['es_principal' => DB::raw('sede_id = ' . $sedeId), 'updated_at' => now()]);
    }

    private function precioModalidadSede(int $modalidadId, int $sedeId): float
    {
        $sede = DB::table('membresias.plan_modalidad_precios_sede')
            ->where('modalidad_id', $modalidadId)->where('sede_id', $sedeId)
            ->where('activo', true)->value('precio');
        return (float) ($sede ?? DB::table('membresias.plan_modalidades')
            ->where('id', $modalidadId)->value('precio_base'));
    }

    private function planesPorSede(int $sedeId)
    {
        if (! Schema::connection('pgsql')->hasTable('membresias.planes')) {
            return collect();
        }

        $query = DB::table('membresias.planes as p')->where('p.activo', true);
        $precio = 'p.precio_base as precio';

        if (Schema::connection('pgsql')->hasTable('membresias.plan_precios_sede')) {
            $query->leftJoin('membresias.plan_precios_sede as pp', function ($join) use ($sedeId): void {
                $join->on('pp.plan_id', '=', 'p.id')
                    ->where('pp.sede_id', '=', $sedeId)
                    ->where('pp.activo', '=', true);
            });
            $precio = DB::raw('COALESCE(pp.precio, p.precio_base) as precio');
        }

        $columnas = [
            'p.id',
            'p.codigo',
            'p.nombre',
            'p.descripcion',
            'p.tipo_duracion',
            'p.duracion',
            'p.requiere_entrenador',
            $precio,
            'p.tarifa_inscripcion',
        ];

        $columnas[] = Schema::connection('pgsql')->hasColumn('membresias.planes', 'tipo_producto')
            ? 'p.tipo_producto'
            : DB::raw("'MEMBRESIA'::varchar as tipo_producto");

        $columnas[] = Schema::connection('pgsql')->hasColumn('membresias.planes', 'tipo_cobro')
            ? 'p.tipo_cobro'
            : DB::raw("'PAGO_UNICO'::varchar as tipo_cobro");

        $columnas[] = Schema::connection('pgsql')->hasColumn('membresias.planes', 'permite_consumidor_final')
            ? 'p.permite_consumidor_final'
            : DB::raw('false as permite_consumidor_final');

        return $query
            ->select($columnas)
            ->orderBy('p.nombre')
            ->get();
    }

    private function contextoVacio(): array
    {
        return [
            'turno' => null,
            'clientes' => [],
            'servicios' => [],
            'planes' => [],
            'membresias' => [],
            'membresias_otras_sedes' => [],
            'productos' => [],
        ];
    }

    private function tipoVentaGeneral(array $detalles): string
    {
        $tipos = collect($detalles)->pluck('tipo')->filter()->unique();
        return $tipos->count() === 1 && in_array($tipos->first(), ['PRODUCTO', 'MEMBRESIA', 'SERVICIO', 'OTRO'], true)
            ? $tipos->first()
            : 'OTRO';
    }

    private function conceptoGeneral(array $detalles): string
    {
        if (count($detalles) === 1) {
            return (string) $detalles[0]['descripcion'];
        }

        return 'Venta POS - ' . count($detalles) . ' ítems';
    }

    /**
     * Regla única de producto vendible en una sede: producto activo con precio
     * activo en esa sede (alias p, ps y ss para el stock de la sede). La usan
     * la lista del POS, el cobro y la Tienda de la app, para que el cliente
     * vea exactamente lo que recepción puede cobrar.
     */
    public function productosVendibles(int $sedeId)
    {
        return DB::table('inventario.productos as p')
            ->join('inventario.producto_precios_sede as ps', function ($join) use ($sedeId): void {
                $join->on('ps.producto_id', '=', 'p.id')
                    ->where('ps.sede_id', '=', $sedeId)
                    ->where('ps.activo', '=', true);
            })
            ->leftJoin('inventario.producto_stock_sede as ss', function ($join) use ($sedeId): void {
                $join->on('ss.producto_id', '=', 'p.id')->where('ss.sede_id', '=', $sedeId);
            })
            ->where('p.activo', true);
    }
}
