<?php

namespace App\Services\Membresias;

use App\Services\Concerns\RegistraAuditoria;
use App\Services\Configuracion\EstadoCatalogoServicio;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MembresiaServicio
{
    use RegistraAuditoria;

    public function __construct(private readonly EstadoCatalogoServicio $estados)
    {
    }

    public function crear(array $datos)
    {
        $sedesHabilitadas = $datos['sedes_habilitadas'] ?? [];
        $asignacionesEntrenador = $datos['asignaciones_entrenador'] ?? [];
        unset($datos['sedes_habilitadas'], $datos['asignaciones_entrenador'], $datos['entrenador_id'], $datos['descuento'], $datos['descuentos'], $datos['descuento_desactivar_id']);

        $plan = DB::table('membresias.planes')->where('id', $datos['plan_id'])->first();
        $modalidad = ! empty($datos['modalidad_id'])
            ? DB::table('membresias.plan_modalidades')
                ->where('id', (int) $datos['modalidad_id'])
                ->where('plan_id', (int) $datos['plan_id'])
                ->where('activo', true)
                ->first()
            : null;

        if (($plan->requiere_modalidades ?? false) && ! $modalidad) {
            throw ValidationException::withMessages([
                'modalidad_id' => 'Selecciona una modalidad activa del plan.',
            ]);
        }

        if (! ($plan->requiere_modalidades ?? false)) {
            $datos['modalidad_id'] = null;
        }

        if (($datos['generar_venta_automatica'] ?? false) && ! ($plan->renovable ?? false)) {
            throw ValidationException::withMessages([
                'generar_venta_automatica' => 'El cobro programado solo aplica a planes renovables.',
            ]);
        }

        $datos['proxima_fecha_cobro'] = ($datos['generar_venta_automatica'] ?? false) && ! empty($datos['dia_pago'])
            ? $this->calcularProximaFechaCobro($datos['fecha_inicio'], (int) $datos['dia_pago'])
            : null;

        $datos['precio_aplicado'] = $this->resolverPrecio(
            (int) $datos['plan_id'],
            $datos['sede_id'] ?? null,
            $modalidad?->id
        );
        $datos['codigo_contrato'] = 'TMP-' . Str::uuid();
        $tipoDuracion = $modalidad?->tipo_duracion ?? $plan->tipo_duracion;
        $duracion = (int) ($modalidad?->duracion ?? $plan->duracion);
        $datos['fecha_fin'] = $this->calcularFechaFin($datos['fecha_inicio'], $tipoDuracion, $duracion);
        if (($plan->tipo_producto ?? null) === 'PASE_DIARIO' || ! ($plan->renovable ?? false)) {
            $datos['renovacion_automatica'] = false;
        } elseif (! array_key_exists('renovacion_automatica', $datos) || $datos['renovacion_automatica'] === null) {
            // Un plan renovable se renueva solo hasta que se apague desde la configuración del contrato.
            $datos['renovacion_automatica'] = true;
        }
        // Solo el pase guarda vigencia propia: sus fechas de contrato son el día de uso.
        if (($plan->tipo_producto ?? null) === 'PASE_DIARIO' && ! empty($datos['vigencia_fin'])) {
            $datos['vigencia_inicio'] = $datos['fecha_inicio'];
        } else {
            unset($datos['vigencia_fin'], $datos['vigencia_inicio']);
        }
        $datos['estado'] = ($plan->requiere_pago ?? true) ? 'PENDIENTE_PAGO' : 'ACTIVA';
        $datos = $this->estados->aplicar($datos, 'MEMBRESIA');
        $datos['created_at'] = now();
        $datos['updated_at'] = now();

        $id = DB::table('membresias.membresias')->insertGetId($datos);
        $codigo = 'MEMB-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT);

        DB::table('membresias.membresias')->where('id', $id)->update([
            'codigo_contrato' => $codigo,
            'entrenador_id' => null,
            'updated_at' => now(),
        ]);

        $this->sincronizarSedes($id, (int) $datos['sede_id'], $sedesHabilitadas);
        $this->sincronizarAsignaciones(
            $id,
            (int) $datos['deportista_id'],
            $datos['fecha_inicio'],
            $asignacionesEntrenador
        );

        DB::table('membresias.membresia_periodos')->insert([
            'membresia_id' => $id,
            'numero_periodo' => 1,
            'fecha_inicio' => $datos['fecha_inicio'],
            'fecha_fin' => $datos['fecha_fin'],
            'precio' => $datos['precio_aplicado'],
            'estado' => $datos['estado'],
            'venta_id' => null,
            'generado_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $membresia = $this->obtenerMembresiaConRelaciones($id);
        $this->auditar('gimnasio', 'CREAR', 'membresias.membresias', $id, null, $membresia);
        return $membresia;
    }

    public function actualizar(int $id, array $datos)
    {
        $sedesHabilitadas = array_key_exists('sedes_habilitadas', $datos) ? $datos['sedes_habilitadas'] : null;
        $asignacionesEntrenador = array_key_exists('asignaciones_entrenador', $datos) ? $datos['asignaciones_entrenador'] : null;
        unset($datos['sedes_habilitadas'], $datos['asignaciones_entrenador'], $datos['entrenador_id'], $datos['descuento'], $datos['descuentos'], $datos['descuento_desactivar_id']);

        $antes = DB::table('membresias.membresias')->where('id', $id)->first();

        if (! empty($datos['renovacion_automatica']) && ! ($antes->renovacion_automatica ?? false)) {
            $planRenovacion = DB::table('membresias.planes')->where('id', $antes->plan_id)->first();
            $condiciones = json_decode((string) ($antes->condiciones_contratadas ?? ''), true);
            if ($antes->cantidad_periodos_contratados === null
                || ($planRenovacion->tipo_producto ?? null) === 'PASE_DIARIO'
                || ! ($planRenovacion->renovable ?? false)
                || ! (is_array($condiciones) && ($condiciones['renovable'] ?? false))
                || empty($condiciones['tipo_duracion']) || (int) ($condiciones['duracion'] ?? 0) < 1
                || (float) ($condiciones['precio_periodo'] ?? 0) <= 0) {
                throw ValidationException::withMessages([
                    'renovacion_automatica' => 'La renovación automática solo aplica a contratos con cuotas de planes renovables.',
                ]);
            }
        }

        // Un contrato con cuotas programadas no puede cambiar sus bases
        // comerciales mediante la edición heredada: desalinearía períodos,
        // ventas emitidas y obligaciones futuras.
        if ($antes && $antes->cantidad_periodos_contratados !== null) {
            foreach (['fecha_inicio', 'dia_pago', 'generar_venta_automatica', 'modalidad_id', 'plan_id', 'precio_aplicado'] as $campo) {
                if (array_key_exists($campo, $datos)) {
                    throw ValidationException::withMessages([
                        $campo => 'Los contratos con cuotas programadas requieren un proceso de modificación contractual auditado.',
                    ]);
                }
            }
        }

        $planActual = DB::table('membresias.planes')->where('id', $antes->plan_id)->first();
        $generarAutomatico = array_key_exists('generar_venta_automatica', $datos)
            ? (bool) $datos['generar_venta_automatica']
            : (bool) ($antes->generar_venta_automatica ?? false);
        $diaPago = array_key_exists('dia_pago', $datos)
            ? ($datos['dia_pago'] ? (int) $datos['dia_pago'] : null)
            : ($antes->dia_pago ? (int) $antes->dia_pago : null);
        $fechaInicioCobro = $datos['fecha_inicio'] ?? $antes->fecha_inicio;

        if ($generarAutomatico && ! ($planActual->renovable ?? false)) {
            throw ValidationException::withMessages([
                'generar_venta_automatica' => 'El cobro programado solo aplica a planes renovables.',
            ]);
        }

        if (
            array_key_exists('generar_venta_automatica', $datos)
            || array_key_exists('dia_pago', $datos)
            || array_key_exists('fecha_inicio', $datos)
        ) {
            $datos['proxima_fecha_cobro'] = $generarAutomatico && $diaPago
                ? $this->calcularProximaFechaCobro($fechaInicioCobro, $diaPago)
                : null;
        }

        if (array_key_exists('fecha_inicio', $datos)) {
            $plan = DB::table('membresias.planes')->where('id', $antes->plan_id)->first();
            $fechaUso = substr((string) $datos['fecha_inicio'], 0, 10);
            if (($plan->tipo_producto ?? null) === 'PASE_DIARIO'
                && (($antes->vigencia_inicio && $fechaUso < substr((string) $antes->vigencia_inicio, 0, 10))
                    || ($antes->vigencia_fin && $fechaUso > substr((string) $antes->vigencia_fin, 0, 10)))) {
                throw ValidationException::withMessages(['fecha_inicio' => 'La fecha de uso debe estar dentro de la vigencia del pase.']);
            }
            if (($plan->tipo_producto ?? null) === 'PASE_DIARIO'
                && $fechaUso !== substr((string) $antes->fecha_inicio, 0, 10)
                && $this->usoPaseConVenta($id)) {
                throw ValidationException::withMessages(['fecha_inicio' => 'Este día de uso ya tiene una venta: no se puede cambiar.']);
            }
            $modalidad = $antes->modalidad_id
                ? DB::table('membresias.plan_modalidades')->where('id', $antes->modalidad_id)->first()
                : null;
            $tipoDuracion = $modalidad?->tipo_duracion ?? $plan->tipo_duracion;
            $duracion = (int) ($modalidad?->duracion ?? $plan->duracion);
            $datos['fecha_fin'] = $this->calcularFechaFin($datos['fecha_inicio'], $tipoDuracion, $duracion);
        }

        if (array_key_exists('estado', $datos)) {
            $datos = $this->estados->aplicar($datos, 'MEMBRESIA');
        }

        $datos['updated_at'] = now();
        DB::table('membresias.membresias')->where('id', $id)->update($datos);

        $actualizada = DB::table('membresias.membresias')->where('id', $id)->first();

        if (in_array(strtoupper((string) $actualizada->estado), ['CANCELADA', 'VENCIDA'], true)) {
            DB::table('entrenamiento.asignaciones_entrenador_cliente')
                ->where('membresia_id', $id)
                ->where('estado', 'ACTIVO')
                ->update([
                    'estado' => 'FINALIZADO',
                    'fecha_fin' => now('America/Guayaquil')->toDateString(),
                    'updated_at' => now(),
                ]);
        }

        if ($sedesHabilitadas !== null) {
            $this->sincronizarSedes($id, (int) $actualizada->sede_id, $sedesHabilitadas);
        }

        if ($asignacionesEntrenador !== null) {
            $this->sincronizarAsignaciones(
                $id,
                (int) $actualizada->deportista_id,
                $actualizada->fecha_inicio,
                $asignacionesEntrenador
            );
        } elseif (array_key_exists('fecha_inicio', $datos)) {
            DB::table('entrenamiento.asignaciones_entrenador_cliente')
                ->where('membresia_id', $id)
                ->where('estado', 'ACTIVO')
                ->update([
                    'fecha_inicio' => $actualizada->fecha_inicio,
                    'updated_at' => now(),
                ]);
        }

        // El día de uso de un pase sin venta vive también en su último período.
        if (array_key_exists('fecha_inicio', $datos)
            && DB::table('membresias.planes')->where('id', $antes->plan_id)->value('tipo_producto') === 'PASE_DIARIO'
            && ! $this->usoPaseConVenta($id)) {
            DB::table('membresias.membresia_periodos')->where('membresia_id', $id)
                ->orderByDesc('numero_periodo')->limit(1)
                ->update(['fecha_inicio' => $actualizada->fecha_inicio, 'fecha_fin' => $actualizada->fecha_fin, 'updated_at' => now()]);
        }

        $membresia = $this->obtenerMembresiaConRelaciones($id);
        $this->auditar('gimnasio', 'ACTUALIZAR', 'membresias.membresias', $id, $antes, $membresia);
        return $membresia;
    }

    private function usoPaseConVenta(int $id): bool
    {
        $ultimo = DB::table('membresias.membresia_periodos as mp')
            ->leftJoin('ventas.ventas as v', 'v.id', '=', 'mp.venta_id')
            ->where('mp.membresia_id', $id)->orderByDesc('mp.numero_periodo')
            ->first(['mp.venta_id', 'v.estado']);

        return $ultimo && $ultimo->venta_id && $ultimo->estado !== 'ANULADA';
    }

    public function obtenerMembresiaConRelaciones(int $id)
    {
        $membresia = DB::table('membresias.membresias')
            ->join('clientes.deportistas', 'membresias.membresias.deportista_id', '=', 'clientes.deportistas.id')
            ->leftJoin('personas.personas as p', 'clientes.deportistas.persona_id', '=', 'p.id')
            ->leftJoin('seguridad.users', 'clientes.deportistas.usuario_id', '=', 'seguridad.users.id')
            ->join('membresias.planes', 'membresias.membresias.plan_id', '=', 'membresias.planes.id')
            ->leftJoin('membresias.plan_modalidades as modalidad', 'membresias.membresias.modalidad_id', '=', 'modalidad.id')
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
                'membresias.planes.generar_venta',
                'membresias.planes.requiere_pago',
                'membresias.planes.requiere_entrenador',
                'membresias.planes.renovable',
                'membresias.planes.requiere_modalidades',
                'modalidad.nombre as modalidad_nombre',
                'modalidad.dias_por_semana as modalidad_dias_por_semana',
                'modalidad.usos_por_semana as modalidad_usos_por_semana',
                'modalidad.uso_ilimitado as modalidad_uso_ilimitado',
                'modalidad.tipo_duracion as modalidad_tipo_duracion',
                'modalidad.duracion as modalidad_duracion',
                'modalidad.modelo_cobro as modalidad_modelo_cobro',
                'modalidad.momento_cobro as modalidad_momento_cobro',
                'institucional.sedes.nombre as sede_nombre',
                'estado_cfg.codigo as estado_codigo',
                'estado_cfg.valor_interno as estado_valor',
                'estado_cfg.nombre as estado_nombre',
                'estado_cfg.color as estado_color'
            )
            ->where('membresias.membresias.id', $id)
            ->first();

        if (! $membresia) {
            return null;
        }

        // Mostrar las condiciones históricas acordadas, no los valores
        // editables actuales del catálogo. Los contratos antiguos sin
        // snapshot conservan el comportamiento anterior.
        $condiciones = $membresia->condiciones_contratadas
            ? json_decode((string) $membresia->condiciones_contratadas, true)
            : null;
        $membresia->condiciones_contratadas = $condiciones;
        if (is_array($condiciones)) {
            $membresia->plan_nombre = $condiciones['plan_nombre'] ?? $membresia->plan_nombre;
            $membresia->modalidad_nombre = $condiciones['modalidad_nombre'] ?? $membresia->modalidad_nombre;
            $membresia->modalidad_tipo_duracion = $condiciones['tipo_duracion'] ?? $membresia->modalidad_tipo_duracion;
            $membresia->modalidad_duracion = $condiciones['duracion'] ?? $membresia->modalidad_duracion;
        }

        // Datos de descuento vigente para precargar correctamente la edición.
        $membresia->descuento_vigente = DB::table('membresias.descuentos_deportistas')
            ->where('deportista_id', (int) $membresia->deportista_id)
            ->where('plan_id', (int) $membresia->plan_id)
            ->where(function ($q) use ($membresia): void {
                if ($membresia->modalidad_id) {
                    $q->where('modalidad_id', $membresia->modalidad_id);
                } else {
                    $q->whereNull('modalidad_id');
                }
            })
            ->where('activo', true)
            ->orderByDesc('fecha_inicio')->orderByDesc('id')
            ->first(['id', 'tipo', 'valor', 'motivo', 'fecha_inicio', 'fecha_fin']);

        $membresia->sedes_habilitadas = DB::table('membresias.membresia_sedes as ms')
            ->join('institucional.sedes as s', 's.id_sede', '=', 'ms.sede_id')
            ->where('ms.membresia_id', $id)
            ->where('ms.activo', true)
            ->orderByDesc('ms.es_principal')
            ->orderBy('s.nombre')
            ->get([
                'ms.sede_id',
                'ms.es_principal',
                'ms.activo',
                's.nombre as sede_nombre',
            ]);

        $membresia->asignaciones_entrenador = DB::table('entrenamiento.asignaciones_entrenador_cliente as a')
            ->join('entrenamiento.entrenadores as e', 'e.id', '=', 'a.entrenador_id')
            ->leftJoin('personas.personas as pe', 'pe.id', '=', 'e.persona_id')
            ->leftJoin('seguridad.users as u', 'u.id', '=', 'e.usuario_id')
            ->leftJoin('agenda.horario_bloques as hb', 'hb.id', '=', 'a.horario_bloque_id')
            ->leftJoin('institucional.sedes as s', 's.id_sede', '=', 'a.sede_id')
            ->where('a.membresia_id', $id)
            ->where('a.estado', 'ACTIVO')
            ->orderBy('s.nombre')
            ->orderBy('u.name')
            ->get([
                'a.id',
                'a.entrenador_id',
                'a.sede_id',
                'a.horario_bloque_id',
                'a.fecha_inicio',
                'a.fecha_fin',
                'a.estado',
                DB::raw('COALESCE(pe.nombre_completo, u.name) as entrenador_nombre'),
                'e.especialidad',
                's.nombre as sede_nombre',
                'hb.nombre as horario_nombre',
            ]);

        $venta = DB::table('ventas.ventas')
            ->where('membresia_id', $id)
            ->where('estado', '!=', 'ANULADA')
            ->orderByDesc('id')
            ->first(['id', 'numero', 'estado', 'total']);

        $membresia->requiere_facturar = (bool) $venta;
        $membresia->venta_id = $venta?->id;
        $membresia->venta_numero = $venta?->numero;
        $membresia->venta_estado = $venta?->estado;
        $membresia->venta_total = $venta?->total;
        $membresia->periodos = $this->periodos($id);
        $membresia->periodo_actual = $membresia->periodos->first();

        // El calendario contractual se expone separado de los períodos
        // deportivos. La cartera es la fuente del saldo efectivamente pagado.
        $membresia->cuotas = DB::table('membresias.membresia_cuotas as c')
            ->leftJoin('ventas.ventas as v', 'v.id', '=', 'c.venta_id')
            ->where('c.membresia_id', $id)
            ->orderBy('c.numero_cuota')
            ->get([
                'c.id', 'c.periodo_id', 'c.numero_cuota', 'c.monto',
                'c.fecha_programada_emision', 'c.fecha_vencimiento',
                'c.estado', 'c.venta_id',
                'v.numero as venta_numero', 'v.estado as venta_estado',
                DB::raw("(SELECT COALESCE(SUM(pg.monto), 0) FROM ventas.pagos pg WHERE pg.venta_id = c.venta_id AND pg.estado = 'CONFIRMADO') as monto_pagado"),
            ]);

        // Estado que ve el usuario (web y app), con una sola regla.
        $membresia->renovacion_iniciada_impaga = $this->renovacionIniciadaImpaga($id);
        $membresia->estado_consulta = $membresia->renovacion_iniciada_impaga && $membresia->estado === 'ACTIVA'
            ? 'PENDIENTE_PAGO' : $membresia->estado;
        $membresia->estado_presentacion = $this->estadoPresentacion($membresia, $membresia->renovacion_iniciada_impaga, now('America/Guayaquil')->toDateString());

        return $membresia;
    }

    /**
     * Inició un período renovado manualmente que todavía no está pagado:
     * el contrato figura ACTIVA pero se muestra "Pendiente de pago".
     */
    public function renovacionIniciadaImpaga(int $membresiaId): bool
    {
        return DB::table('membresias.membresia_periodos as pr')
            ->leftJoin('ventas.ventas as vr', 'vr.id', '=', 'pr.venta_id')
            ->where('pr.membresia_id', $membresiaId)
            ->where('pr.renovacion_manual', true)
            ->where('pr.fecha_inicio', '<=', now('America/Guayaquil')->toDateString())
            ->where(function ($q): void {
                $q->whereNull('pr.venta_id')->orWhere('vr.estado', '!=', 'PAGADA');
            })->exists();
    }

    /**
     * Resumen de una membresía para el cliente en la app (Mis membresías):
     * condiciones, pagos, períodos, cuotas e historial.
     */
    public function resumenParaCliente(int $id): ?array
    {
        $m = $this->obtenerMembresiaConRelaciones($id);
        if (! $m) return null;

        // El origen contractual procede del snapshot histórico y no de
        // la fecha_fin actual (que pudo extenderse por reactivaciones).
        $contratacion = DB::table('membresias.membresia_condiciones_historial')
            ->where('membresia_id', $m->id)->where('accion', 'CONTRATACION')
            ->orderBy('version')->first(['condiciones']);
        $original = $contratacion
            ? (json_decode((string) $contratacion->condiciones, true) ?: null) : null;
        $fechaFinOriginal = is_array($original)
            ? ($original['fecha_fin'] ?? null) : null;
        $cuotas = collect($m->cuotas ?? []);
        $pagadoConfirmado = round((float) $cuotas->sum('monto_pagado'), 2);
        $saldoEmitido = round((float) $cuotas
            ->filter(fn ($c) => $c->venta_id && $c->venta_estado !== 'ANULADA')
            ->sum(fn ($c) => max(0, (float) $c->monto - (float) $c->monto_pagado)), 2);
        $hoy = now('America/Guayaquil')->toDateString();
        $periodos = collect($m->periodos ?? []);
        $periodoVigente = $periodos->first(fn ($periodo) =>
            substr((string) $periodo->fecha_inicio, 0, 10) <= $hoy
            && substr((string) $periodo->fecha_fin, 0, 10) >= $hoy
        );
        $periodosFuturos = $periodos
            ->filter(fn ($periodo) => substr((string) $periodo->fecha_inicio, 0, 10) > $hoy)
            ->sortBy('numero_periodo')
            ->map(fn ($periodo) => [
                'id' => $periodo->id,
                'numero_periodo' => $periodo->numero_periodo,
                'fecha_inicio' => $periodo->fecha_inicio,
                'fecha_fin' => $periodo->fecha_fin,
                'estado' => $periodo->estado,
                'venta_estado' => $periodo->venta_estado,
                'renovacion_manual' => (bool) ($periodo->renovacion_manual ?? false),
            ])->values()->all();
        $periodosRenovados = $periodos
            ->filter(fn ($periodo) => (bool) ($periodo->renovacion_manual ?? false))
            ->map(fn ($periodo) => [
                'id' => $periodo->id,
                'numero_periodo' => $periodo->numero_periodo,
                'fecha_inicio' => $periodo->fecha_inicio,
                'fecha_fin' => $periodo->fecha_fin,
                'estado' => $periodo->estado,
                'venta_estado' => $periodo->venta_estado,
                'precio' => $periodo->precio,
            ])->values()->all();

        // Vista informativa en tiempo real: no confundir ACTIVA con
        // un nuevo período que inició sin venta totalmente pagada.
        // Las restricciones operativas de ingreso siguen en Laravel.
        $renovacionImpaga = (bool) ($m->renovacion_iniciada_impaga ?? false);

        return [
            'id' => $m->id,
            'codigo_contrato' => $m->codigo_contrato,
            'plan_nombre' => $m->plan_nombre,
            'modalidad_nombre' => $m->modalidad_nombre,
            'tipo_producto' => $m->tipo_producto,
            'tipo_cobro' => $m->tipo_cobro,
            'cantidad_periodos_contratados' => $m->cantidad_periodos_contratados ?? null,
            'estado' => $m->estado,
            'estado_consulta' => $renovacionImpaga && $m->estado === 'ACTIVA'
                ? 'PENDIENTE_PAGO' : $m->estado,
            'renovacion_iniciada_impaga' => $renovacionImpaga,
            'estado_nombre' => $m->estado_nombre,
            'fecha_inicio' => $m->fecha_inicio,
            'fecha_fin' => $m->fecha_fin,
            'fecha_fin_original' => $fechaFinOriginal,
            'fecha_fin_vigente' => $m->fecha_fin,
            // Vigencia del pase diario asignada por el administrador.
            'vigencia_inicio' => $m->vigencia_inicio ?? null,
            'vigencia_fin' => $m->vigencia_fin ?? null,
            'estado_presentacion' => $m->estado_presentacion,
            'total_pagado_confirmado' => $pagadoConfirmado,
            'saldo_ventas_emitidas' => $saldoEmitido,
            'periodos_renovados' => $periodosRenovados,
            'periodo_vigente' => $periodoVigente,
            'periodos_futuros' => $periodosFuturos,
            'precio_aplicado' => $m->precio_aplicado,
            'sede_nombre' => $m->sede_nombre,
            'sedes_habilitadas' => $m->sedes_habilitadas,
            'asignaciones_entrenador' => $m->asignaciones_entrenador,
            'modalidad_dias_por_semana' => $m->modalidad_dias_por_semana,
            'modalidad_usos_por_semana' => $m->modalidad_usos_por_semana,
            'modalidad_uso_ilimitado' => $m->modalidad_uso_ilimitado,
            'modalidad_tipo_duracion' => $m->modalidad_tipo_duracion,
            'modalidad_duracion' => $m->modalidad_duracion,
            'renovable' => $m->renovable,
            'renovacion_automatica' => $m->renovacion_automatica ?? null,
            'requiere_pago' => $m->requiere_pago,
            'requiere_entrenador' => $m->requiere_entrenador,
            'proxima_fecha_cobro' => $m->proxima_fecha_cobro ?? null,
            'venta_numero' => $m->venta_numero,
            'venta_estado' => $m->venta_estado,
            'venta_total' => $m->venta_total,
            'periodos' => $m->periodos,
            'cuotas' => $m->cuotas,
            'reprogramaciones' => DB::table('membresias.membresia_reprogramaciones')
                ->where('membresia_id', $m->id)
                ->where('estado', 'APLICADA')
                ->orderByDesc('id')->limit(20)->get([
                    'id', 'cuota_id', 'emision_anterior', 'emision_nueva',
                    'vencimiento_anterior', 'vencimiento_nuevo',
                    'vigencia_fin_anterior', 'vigencia_fin_nueva', 'estado',
                ]),
            'suspensiones' => DB::table('membresias.membresia_suspensiones')
                ->where('membresia_id', $m->id)
                ->orderByDesc('id')->limit(10)->get([
                    'id', 'tipo', 'estado', 'fecha_inicio', 'fecha_fin_prevista',
                    'fecha_fin_real', 'dias_reconocidos', 'fecha_fin_original', 'fecha_fin_ajustada',
                ]),
        ];
    }

    /**
     * Estado que ve el cliente, con la misma regla de la web
     * (train-gym-web/src/features/gimnasio/components/estadoMembresia.js):
     * el pase diario se vende por día, así que fuera de su día de uso se
     * muestra "Disponible" mientras dure la vigencia que asignó el administrador.
     *
     * @return array{codigo: string, label: string}
     */
    public function estadoPresentacion(object $m, bool $renovacionImpaga, string $hoy): array
    {
        $etiquetas = [
            'PENDIENTE_PAGO' => 'Pendiente de pago', 'ACTIVA' => 'Activa', 'CONGELADA' => 'Congelada',
            'VENCIDA' => 'Vencida', 'CANCELADA' => 'Cancelada',
        ];
        $estado = strtoupper((string) $m->estado);
        $consulta = $renovacionImpaga && $estado === 'ACTIVA' ? 'PENDIENTE_PAGO' : $estado;
        $normal = ['codigo' => $consulta, 'label' => $etiquetas[$consulta] ?? $consulta];

        if ($m->tipo_producto !== 'PASE_DIARIO' || in_array($estado, ['CANCELADA', 'CONGELADA'], true)) {
            return $normal;
        }

        $vigenciaFin = $m->vigencia_fin ? substr((string) $m->vigencia_fin, 0, 10) : null;
        if ($vigenciaFin && $vigenciaFin < $hoy) {
            return ['codigo' => 'VIGENCIA_TERMINADA', 'label' => 'Vigencia terminada'];
        }
        $inicio = substr((string) $m->fecha_inicio, 0, 10);
        $fin = substr((string) $m->fecha_fin, 0, 10);
        if ($estado === 'ACTIVA' && $inicio <= $hoy && $fin >= $hoy) {
            return ['codigo' => 'VIGENTE_HOY', 'label' => 'Vigente hoy'];
        }
        if ($estado === 'PENDIENTE_PAGO' && $fin >= $hoy) {
            return $normal;
        }

        return ['codigo' => 'DISPONIBLE', 'label' => 'Disponible'];
    }

    public function periodos(int $membresiaId)
    {
        return DB::table('membresias.membresia_periodos as p')
            ->leftJoin('ventas.ventas as v', 'v.id', '=', 'p.venta_id')
            ->where('p.membresia_id', $membresiaId)
            ->orderByDesc('p.numero_periodo')
            ->get([
                'p.id',
                'p.numero_periodo',
                'p.renovacion_manual',
                'p.fecha_inicio',
                'p.fecha_fin',
                'p.precio',
                'p.estado',
                'p.venta_id',
                'v.numero as venta_numero',
                'v.estado as venta_estado',
                'v.total as venta_total',
                'p.generado_at',
            ]);
    }

    public function crearSiguientePeriodo(int $membresiaId): object
    {
        $membresia = DB::table('membresias.membresias')->where('id', $membresiaId)->lockForUpdate()->first();

        if (! $membresia) {
            throw ValidationException::withMessages([
                'membresia_id' => 'La membresía no existe.',
            ]);
        }

        $plan = DB::table('membresias.planes')->where('id', $membresia->plan_id)->first();
        if (! $plan || ! ($plan->renovable ?? false)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'membresia_id' => 'El plan de esta membresía no permite renovación.',
            ]);
        }

        $ultimo = DB::table('membresias.membresia_periodos')
            ->where('membresia_id', $membresiaId)
            ->orderByDesc('numero_periodo')
            ->lockForUpdate()
            ->first();

        $inicio = $ultimo
            ? Carbon::parse($ultimo->fecha_fin)->addDay()->toDateString()
            : Carbon::parse($membresia->fecha_fin)->addDay()->toDateString();

        $numero = $ultimo ? ((int) $ultimo->numero_periodo + 1) : 1;
        $modalidad = $membresia->modalidad_id
            ? DB::table('membresias.plan_modalidades')->where('id', $membresia->modalidad_id)->first()
            : null;
        $tipoDuracion = $modalidad?->tipo_duracion ?? $plan->tipo_duracion;
        $duracion = (int) ($modalidad?->duracion ?? $plan->duracion);
        $fin = $this->calcularFechaFin($inicio, $tipoDuracion, $duracion);
        $precio = $this->resolverPrecio((int) $plan->id, $membresia->sede_id, $membresia->modalidad_id);
        // Si el contrato tiene configurado su precio de renovación, manda esa configuración.
        $contrato = app(ContratoMembresiaServicio::class);
        [$precio, $origenPrecio] = $contrato->precioRenovacion($membresia, $precio, $ultimo ? (float) $ultimo->precio : null, 'tarifa vigente de la sede');

        $estadoValor = ($plan->requiere_pago ?? true) ? 'PENDIENTE_PAGO' : 'ACTIVA';
        $estadoMembresia = $this->estados->aplicar(['estado' => $estadoValor], 'MEMBRESIA');

        $id = DB::table('membresias.membresia_periodos')->insertGetId([
            'membresia_id' => $membresiaId,
            'numero_periodo' => $numero,
            'fecha_inicio' => $inicio,
            'fecha_fin' => $fin,
            'precio' => $precio,
            'estado' => $estadoValor,
            'venta_id' => null,
            'generado_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('membresias.membresias')->where('id', $membresiaId)->update([
            'fecha_inicio' => $inicio,
            'fecha_fin' => $fin,
            'precio_aplicado' => $precio,
            'estado' => $estadoMembresia['estado'],
            'estado_id' => $estadoMembresia['estado_id'] ?? null,
            'updated_at' => now(),
        ]);

        $periodo = DB::table('membresias.membresia_periodos')->where('id', $id)->first();

        if ($ultimo) {
            $contrato->registrarPrecioRenovado($membresiaId, (int) $numero, (float) $ultimo->precio, (float) $precio, $origenPrecio);
        }

        // Antes de generar la venta: así el cobro del período nuevo ya toma su descuento.
        app(DescuentoDeportistaServicio::class)->continuarEnPeriodo($id, auth()->id());

        $this->auditar(
            'gimnasio',
            'RENOVAR_MEMBRESIA',
            'membresias.membresia_periodos',
            $id,
            $ultimo,
            $periodo,
            'Nuevo período generado para la membresía #' . $membresiaId . '.'
        );

        return $periodo;
    }

    public function vincularVentaPeriodo(int $periodoId, int $ventaId): void
    {
        $antes = DB::table('membresias.membresia_periodos')->where('id', $periodoId)->first();

        DB::table('membresias.membresia_periodos')->where('id', $periodoId)->update([
            'venta_id' => $ventaId,
            'updated_at' => now(),
        ]);

        $despues = DB::table('membresias.membresia_periodos')->where('id', $periodoId)->first();

        $this->auditar(
            'gimnasio',
            'VINCULAR_VENTA',
            'membresias.membresia_periodos',
            $periodoId,
            $antes,
            $despues,
            'Venta #' . $ventaId . ' vinculada al período de membresía.'
        );
    }

    private function sincronizarSedes(int $membresiaId, int $sedePrincipalId, array $sedesHabilitadas): void
    {
        $ids = collect($sedesHabilitadas)
            ->map(fn ($item) => is_array($item) ? ($item['sede_id'] ?? null) : $item)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->push($sedePrincipalId)
            ->unique()
            ->values();

        DB::table('membresias.membresia_sedes')
            ->where('membresia_id', $membresiaId)
            ->whereNotIn('sede_id', $ids->all())
            ->update(['activo' => false, 'es_principal' => false, 'updated_at' => now()]);

        foreach ($ids as $sedeId) {
            DB::table('membresias.membresia_sedes')->updateOrInsert(
                ['membresia_id' => $membresiaId, 'sede_id' => $sedeId],
                [
                    'es_principal' => $sedeId === $sedePrincipalId,
                    'activo' => true,
                    'updated_at' => now(),
                    'created_at' => now(),
                ],
            );
        }

        DB::table('membresias.membresia_sedes')
            ->where('membresia_id', $membresiaId)
            ->where('sede_id', '!=', $sedePrincipalId)
            ->update(['es_principal' => false, 'updated_at' => now()]);
    }

    private function sincronizarAsignaciones(int $membresiaId, int $deportistaId, string $fechaInicio, array $asignaciones): void
    {
        $deseadas = collect($asignaciones)
            ->map(fn ($a) => [
                'entrenador_id' => (int) $a['entrenador_id'],
                'sede_id' => (int) $a['sede_id'],
                'horario_bloque_id' => (int) $a['horario_bloque_id'],
            ])
            ->unique(fn ($a) => $a['entrenador_id'] . ':' . $a['sede_id'] . ':' . $a['horario_bloque_id'])
            ->values();

        $actuales = DB::table('entrenamiento.asignaciones_entrenador_cliente')
            ->where('membresia_id', $membresiaId)
            ->where('estado', 'ACTIVO')
            ->get();

        foreach ($actuales as $actual) {
            $mantener = $deseadas->contains(fn ($a) =>
                $a['entrenador_id'] === (int) $actual->entrenador_id
                && $a['sede_id'] === (int) $actual->sede_id
                && $a['horario_bloque_id'] === (int) $actual->horario_bloque_id
            );

            if (! $mantener) {
                DB::table('entrenamiento.asignaciones_entrenador_cliente')
                    ->where('id', $actual->id)
                    ->update([
                        'estado' => 'FINALIZADO',
                        'fecha_fin' => now('America/Guayaquil')->toDateString(),
                        'updated_at' => now(),
                    ]);
            }
        }

        foreach ($deseadas as $asignacion) {
            $existe = $actuales->first(fn ($actual) =>
                (int) $actual->entrenador_id === $asignacion['entrenador_id']
                && (int) $actual->sede_id === $asignacion['sede_id']
                && (int) $actual->horario_bloque_id === $asignacion['horario_bloque_id']
            );

            if ($existe) {
                DB::table('entrenamiento.asignaciones_entrenador_cliente')
                    ->where('id', $existe->id)
                    ->update([
                        'fecha_inicio' => $fechaInicio,
                        'updated_at' => now(),
                    ]);
                continue;
            }

            DB::table('entrenamiento.asignaciones_entrenador_cliente')->insert([
                'entrenador_id' => $asignacion['entrenador_id'],
                'deportista_id' => $deportistaId,
                'membresia_id' => $membresiaId,
                'sede_id' => $asignacion['sede_id'],
                'horario_bloque_id' => $asignacion['horario_bloque_id'],
                'tipo_asignacion' => 'MEMBRESIA',
                'estado' => 'ACTIVO',
                'fecha_inicio' => $fechaInicio,
                'fecha_fin' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function calcularProximaFechaCobro(string $fechaInicio, int $diaPago): string
    {
        $inicio = Carbon::parse($fechaInicio)->startOfDay();
        $diaPago = max(1, min(31, $diaPago));

        $candidato = $inicio->copy()->startOfMonth();
        $candidato->day(min($diaPago, $candidato->daysInMonth));

        if ($candidato->lt($inicio)) {
            $candidato = $inicio->copy()->addMonthNoOverflow()->startOfMonth();
            $candidato->day(min($diaPago, $candidato->daysInMonth));
        }

        return $candidato->toDateString();
    }

    private function calcularFechaFin(string $fechaInicio, string $tipoDuracion, int $duracion): string
    {
        $inicio = Carbon::parse($fechaInicio)->startOfDay();

        return match ($tipoDuracion) {
            'DIAS' => $inicio->copy()->addDays(max($duracion - 1, 0))->toDateString(),
            'SEMANAS' => $inicio->copy()->addWeeks($duracion)->subDay()->toDateString(),
            'MESES' => $inicio->copy()->addMonthsNoOverflow($duracion)->subDay()->toDateString(),
            'ANIOS' => $inicio->copy()->addYears($duracion)->subDay()->toDateString(),
            default => $inicio->toDateString(),
        };
    }

    /** Tarifa del plan (o de su modalidad) en una sede; sin tarifa propia usa el precio base. */
    public function resolverPrecio(int $planId, mixed $sedeId, mixed $modalidadId = null): float
    {
        if ($modalidadId) {
            if ($sedeId) {
                $precioSede = DB::table('membresias.plan_modalidad_precios_sede')
                    ->where('modalidad_id', (int) $modalidadId)
                    ->where('sede_id', $sedeId)
                    ->where('activo', true)
                    ->value('precio');

                if ($precioSede !== null) {
                    return (float) $precioSede;
                }
            }

            return (float) DB::table('membresias.plan_modalidades')
                ->where('id', (int) $modalidadId)
                ->where('plan_id', $planId)
                ->value('precio_base');
        }

        if ($sedeId) {
            $precioSede = DB::table('membresias.plan_precios_sede')
                ->where('plan_id', $planId)
                ->where('sede_id', $sedeId)
                ->where('activo', true)
                ->value('precio');

            if ($precioSede !== null) {
                return (float) $precioSede;
            }
        }

        return (float) DB::table('membresias.planes')->where('id', $planId)->value('precio_base');
    }
}
