<?php

namespace App\Services\Ventas\Reportes;

use App\Services\Membresias\RenovacionAutomaticaMembresiaServicio;
use App\Services\Seguridad\AlcanceOperativoService;
use Illuminate\Support\Facades\DB;

/**
 * Renovaciones de membresías: una fila por contrato vigente con su período actual, si se
 * renueva solo o a mano, si ya tiene el mes siguiente y, si no, cuándo se renovará o por
 * qué no. Sigue las mismas reglas que la renovación automática nocturna (00:03): contrato
 * ACTIVO, renovación automática encendida, todo pagado y faltan 7 días o menos para terminar.
 */
class RenovacionesMembresiasServicio
{
    use FiltraColumnasReporte;

    private const COLUMNAS = ['cliente', 'codigo_contrato', 'plan', 'tipo_renovacion', 'fecha_fin', 'fecha_clave', 'sede'];

    /** RENOVADA: ya tiene el período siguiente. Las demás explican qué pasará al terminar. */
    public const SITUACIONES = ['RENOVADA', 'PROGRAMADA', 'DEUDA', 'MANUAL', 'CONGELADA', 'VENCIDA'];

    public function __construct(private readonly AlcanceOperativoService $alcance)
    {
    }

    public function consultar(array $filtros, int $usuarioId): array
    {
        $sedesPermitidas = $this->alcance->sedesPermitidas($usuarioId, 'maneja_caja');
        $sedes = collect(is_array($filtros['sede_id'] ?? null) ? $filtros['sede_id'] : [$filtros['sede_id'] ?? null])
            ->filter()->map(fn ($id) => (int) $id)->intersect($sedesPermitidas)->values()->all() ?: $sedesPermitidas;
        $sedesSql = implode(',', array_map('intval', $sedes ?: [0]));
        $anticipacion = RenovacionAutomaticaMembresiaServicio::DIAS_ANTICIPACION;

        $saldo = fn (string $venta) => "GREATEST({$venta}.total - (SELECT COALESCE(SUM(pg.monto), 0) FROM ventas.pagos pg
            WHERE pg.venta_id = {$venta}.id AND pg.estado = 'CONFIRMADO'), 0)";
        // Toda venta del contrato sin pagar (no anulada) impide la renovación automática.
        $deuda = "(SELECT COALESCE(SUM(GREATEST(vv.total - (SELECT COALESCE(SUM(pp.monto), 0) FROM ventas.pagos pp
            WHERE pp.venta_id = vv.id AND pp.estado = 'CONFIRMADO'), 0)), 0)
            FROM ventas.ventas vv WHERE vv.membresia_id = m.id AND vv.estado NOT IN ('ANULADA', 'PAGADA'))";
        // Un período empezado sin venta también es deuda (la cuota se emite al iniciar).
        $sinVenta = "(SELECT COUNT(*) FROM membresias.membresia_periodos px WHERE px.membresia_id = m.id
            AND px.estado <> 'CANCELADA' AND px.venta_id IS NULL AND px.fecha_inicio <= CURRENT_DATE)";

        $base = "
            SELECT m.id, m.codigo_contrato, COALESCE(s.nombre, 'Sin sede') AS sede, plan.nombre AS plan,
                COALESCE(NULLIF(TRIM(persona.nombre_completo), ''), NULLIF(TRIM(cu.name), ''), 'Cliente sin nombre') AS cliente,
                COALESCE(NULLIF(TRIM(persona.identificacion), ''), NULLIF(TRIM(cu.cedula), '')) AS identificacion,
                COALESCE(NULLIF(TRIM(tutor.telefono), ''), NULLIF(TRIM(persona.telefono), ''), NULLIF(TRIM(d.telefono), '')) AS telefono,
                NULLIF(TRIM(tutor.nombre_completo), '') AS tutor,
                m.estado AS estado_membresia, COALESCE(m.renovacion_automatica, false) AS automatica,
                CASE WHEN COALESCE(m.renovacion_automatica, false) THEN 'Automática' ELSE 'Manual' END AS tipo_renovacion,
                pa.numero_periodo, pa.fecha_inicio, pa.fecha_fin,
                va.numero AS venta_actual, va.estado AS venta_actual_estado,
                CASE WHEN va.id IS NULL THEN NULL ELSE {$saldo('va')} END AS saldo_actual,
                ps.fecha_inicio AS proximo_inicio, ps.fecha_fin AS proximo_fin, ps.estado AS proximo_estado,
                vs.numero AS proxima_venta, vs.estado AS proxima_venta_estado,
                CASE WHEN vs.id IS NULL THEN NULL ELSE {$saldo('vs')} END AS proximo_saldo,
                COALESCE(vs.total, GREATEST(ps.precio - COALESCE(ps.descuento_importe, 0), 0)) AS proximo_monto,
                ps.renovacion_manual AS proximo_manual,
                {$deuda} AS deuda, {$sinVenta} AS periodos_sin_venta,
                (pa.fecha_fin - CURRENT_DATE) AS dias_restantes
            FROM membresias.membresias m
            JOIN membresias.planes plan ON plan.id = m.plan_id
            JOIN clientes.deportistas d ON d.id = m.deportista_id
            LEFT JOIN personas.personas persona ON persona.id = d.persona_id
            LEFT JOIN seguridad.users cu ON cu.id = d.usuario_id
            LEFT JOIN institucional.sedes s ON s.id_sede = m.sede_id
            LEFT JOIN personas.personas tutor ON tutor.id = (SELECT r.representante_persona_id FROM clientes.deportista_representantes r
                WHERE r.deportista_id = d.id AND r.activo AND r.responsable_pago ORDER BY r.es_principal DESC, r.id LIMIT 1)
            -- Período actual: el último que ya empezó; si ninguno empezó, el primero.
            JOIN LATERAL (SELECT p.* FROM membresias.membresia_periodos p
                WHERE p.membresia_id = m.id AND p.estado <> 'CANCELADA'
                ORDER BY (p.fecha_inicio <= CURRENT_DATE) DESC,
                    CASE WHEN p.fecha_inicio <= CURRENT_DATE THEN -p.numero_periodo ELSE p.numero_periodo END
                LIMIT 1) pa ON true
            LEFT JOIN ventas.ventas va ON va.id = pa.venta_id
            LEFT JOIN LATERAL (SELECT p.* FROM membresias.membresia_periodos p
                WHERE p.membresia_id = m.id AND p.estado <> 'CANCELADA' AND p.numero_periodo > pa.numero_periodo
                ORDER BY p.numero_periodo LIMIT 1) ps ON true
            LEFT JOIN ventas.ventas vs ON vs.id = ps.venta_id
            WHERE m.sede_id IN ({$sedesSql})
              AND m.cantidad_periodos_contratados IS NOT NULL
              AND COALESCE(plan.tipo_producto, 'MEMBRESIA') <> 'PASE_DIARIO'
              AND UPPER(COALESCE(m.estado, '')) NOT IN ('ANULADA', 'CANCELADA', 'FINALIZADA')
              -- Un contrato vencido que ya fue reemplazado por otro del mismo cliente no se muestra.
              AND NOT (m.estado = 'VENCIDA' AND EXISTS (SELECT 1 FROM membresias.membresias otra
                  WHERE otra.deportista_id = m.deportista_id AND otra.id <> m.id
                  AND otra.estado IN ('ACTIVA', 'CONGELADA', 'PENDIENTE_PAGO')))";

        $situacion = "CASE
            WHEN proximo_inicio IS NOT NULL THEN 'RENOVADA'
            WHEN estado_membresia = 'VENCIDA' THEN 'VENCIDA'
            WHEN estado_membresia = 'CONGELADA' THEN 'CONGELADA'
            WHEN NOT automatica THEN 'MANUAL'
            WHEN deuda > 0 OR periodos_sin_venta > 0 OR estado_membresia <> 'ACTIVA' THEN 'DEUDA'
            ELSE 'PROGRAMADA' END";
        // Fecha que importa en cada caso: inicio del mes ya renovado, noche en que se renueva
        // solo (7 días antes de terminar, o la próxima noche si ese día ya pasó) o fin del período.
        $fechaClave = "CASE
            WHEN proximo_inicio IS NOT NULL THEN proximo_inicio
            WHEN {$situacion} = 'PROGRAMADA' THEN GREATEST(fecha_fin - {$anticipacion}, CURRENT_DATE + 1)
            ELSE fecha_fin END";

        $query = DB::query()->fromSub(DB::query()->fromRaw("({$base}) AS base")->select('*'), 'b')
            ->select('*')
            ->selectRaw("{$situacion} AS situacion")
            ->selectRaw("{$fechaClave} AS fecha_clave");

        if (! empty($filtros['busqueda'])) {
            $texto = '%' . mb_strtolower((string) $filtros['busqueda']) . '%';
            $query->where(fn ($q) => $q->whereRaw('LOWER(codigo_contrato) LIKE ?', [$texto])
                ->orWhereRaw('LOWER(cliente) LIKE ?', [$texto])
                ->orWhereRaw("LOWER(COALESCE(identificacion, '')) LIKE ?", [$texto])
                ->orWhereRaw('LOWER(plan) LIKE ?', [$texto]));
        }

        [$reporte, $opcionesFiltro] = $this->filtrarColumnas($query, $filtros, self::COLUMNAS);

        // Tarjetas: se cuentan antes de filtrar por situación.
        $conteo = (clone $reporte)->selectRaw('situacion, COUNT(*) AS total')->groupBy('situacion')->pluck('total', 'situacion');
        $porCobrar = (clone $reporte)->where('situacion', 'RENOVADA')
            ->selectRaw("SUM(CASE WHEN COALESCE(proxima_venta_estado, '') <> 'PAGADA' THEN 1 ELSE 0 END) AS cantidad")
            ->selectRaw('COALESCE(SUM(CASE WHEN COALESCE(proxima_venta_estado, \'\') <> \'PAGADA\' THEN COALESCE(proximo_saldo, proximo_monto) ELSE 0 END), 0) AS monto')
            ->first();
        $proximos7 = (clone $reporte)->where('situacion', 'PROGRAMADA')
            ->whereRaw('fecha_clave <= CURRENT_DATE + 7')->count();
        $deudaTotal = (clone $reporte)->where('situacion', 'DEUDA')->sum('deuda');

        $situaciones = array_values(array_intersect(
            (array) ($filtros['situacion'] ?? []), self::SITUACIONES));
        if ($situaciones) {
            $reporte->whereIn('situacion', $situaciones);
        }
        if (! empty($filtros['proximos_7'])) {
            $reporte->where('situacion', 'PROGRAMADA')->whereRaw('fecha_clave <= CURRENT_DATE + 7');
        }

        $paginador = $reporte
            ->orderByRaw("CASE situacion WHEN 'DEUDA' THEN 1 WHEN 'VENCIDA' THEN 2 WHEN 'MANUAL' THEN 3 WHEN 'PROGRAMADA' THEN 4 WHEN 'CONGELADA' THEN 5 ELSE 6 END")
            ->orderBy('fecha_clave')
            ->orderBy('cliente')
            ->paginate($filtros['per_page'] ?? 10, ['*'], 'page', $filtros['page'] ?? 1);

        return [
            'datos' => $paginador->items(),
            'meta' => [
                'pagina_actual' => $paginador->currentPage(),
                'por_pagina' => $paginador->perPage(),
                'total' => $paginador->total(),
                'ultima_pagina' => $paginador->lastPage(),
                'resumen' => [
                    'situaciones' => collect(self::SITUACIONES)->mapWithKeys(fn ($s) => [$s => (int) ($conteo[$s] ?? 0)]),
                    'renovadas_por_cobrar' => (int) ($porCobrar->cantidad ?? 0),
                    'renovadas_por_cobrar_monto' => round((float) ($porCobrar->monto ?? 0), 2),
                    'proximos_7' => $proximos7,
                    'deuda_total' => round((float) $deudaTotal, 2),
                    'dias_anticipacion' => $anticipacion,
                ],
                'opciones_filtro' => $opcionesFiltro,
                'catalogos' => [
                    'sedes' => DB::table('institucional.sedes')->whereIn('id_sede', $sedesPermitidas)
                        ->where('activo', true)->orderBy('nombre')->get(['id_sede as id', 'nombre']),
                ],
            ],
        ];
    }
}
