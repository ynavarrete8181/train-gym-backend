<?php

namespace App\Services\Alertas;

use App\Services\Membresias\RenovacionContratoProgramadoServicio;
use App\Services\Seguridad\AvisoUsuarioService;
use App\Support\FechaNegocio;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Resumen diario de membresías para superadministradores y administradores de
 * cada sede, después del proceso nocturno. Un aviso por tema y sede, con el
 * nombre de cada cliente:
 *  - renovaciones automáticas de hoy;
 *  - renovaciones que no se pudieron hacer, con su motivo;
 *  - ventas de cuotas que emitió el sistema hoy;
 *  - membresías que vencen en los próximos 7 días y las que vencieron ayer.
 * No repite un aviso del mismo día si el proceso corre otra vez.
 */
class ResumenMembresiasAdministradoresServicio
{
    public const ROLES = ['SUPERADMINISTRADOR', 'ADMINISTRADOR'];
    private const MAX_LINEAS = 25;

    public function __construct(
        private readonly AvisoUsuarioService $avisos,
        private readonly AlertaOperativaServicio $alertas,
        private readonly RenovacionContratoProgramadoServicio $renovacion,
    ) {
    }

    public function procesar(?string $fecha = null): array
    {
        $hoy = Carbon::parse($fecha ?: FechaNegocio::hoy())->toDateString();
        $secciones = [
            'RENOVACIONES_HOY' => [
                'titulo' => 'Renovaciones automáticas de hoy',
                'vista' => 'REPORTES-MEMBRESIAS-NUEVAS-RENOVACIONES',
                'filas' => $this->renovacionesDeHoy($hoy),
                'pie' => 'La venta de cada renovación aparece en Ventas → Cuentas abiertas el día que empieza su período; si el cliente paga antes, usa «Cobrar por adelantado» en Renovaciones.',
            ],
            'RENOVACIONES_FALLIDAS' => [
                'titulo' => 'Renovaciones que no se realizaron',
                'vista' => 'GIMNASIO-MEMBRESIAS',
                'filas' => $this->renovacionesNoRealizadas($hoy),
            ],
            'VENTAS_EMITIDAS' => [
                'titulo' => 'Ventas de membresías emitidas por el sistema',
                'vista' => 'VENTAS-VENTAS',
                'filas' => $this->ventasEmitidas($hoy),
                'pie' => 'Están en Ventas → Cuentas abiertas para cobrarlas.',
            ],
            'POR_VENCER' => [
                'titulo' => 'Membresías por vencer y vencidas',
                'vista' => 'REPORTES-MEMBRESIAS-POR-VENCER',
                'filas' => $this->porVencerYVencidas($hoy),
            ],
        ];

        $enviados = 0;
        $resumen = [];
        foreach ($secciones as $clave => $seccion) {
            $resumen[$clave] = $seccion['filas']->count();
            foreach ($seccion['filas']->groupBy('sede_id') as $sedeId => $filas) {
                $mensaje = $this->mensaje($filas) . (isset($seccion['pie']) ? "\n" . $seccion['pie'] : '');
                $referenciaId = (int) (str_replace('-', '', $hoy) . str_pad((string) $sedeId, 3, '0', STR_PAD_LEFT));
                foreach ($this->alertas->usuariosDeSede((int) $sedeId, self::ROLES) as $usuarioId) {
                    $yaEnviado = DB::table('seguridad.avisos_usuario')->where('usuario_id', $usuarioId)
                        ->where('tipo', 'RESUMEN_MEMBRESIAS')->where('referencia_tipo', $clave)
                        ->where('referencia_id', $referenciaId)->exists();
                    if ($yaEnviado) {
                        continue;
                    }
                    $this->avisos->registrar($usuarioId, 'RESUMEN_MEMBRESIAS',
                        mb_substr($seccion['titulo'] . ' (' . $filas->count() . ')', 0, 180),
                        $mensaje, $seccion['vista'], $clave, $referenciaId);
                    $enviados++;
                }
            }
        }

        return ['fecha' => $hoy, 'secciones' => $resumen, 'avisos_enviados' => $enviados];
    }

    /** Contratos renovados hoy por el proceso automático, con su nuevo período. */
    public function renovacionesDeHoy(string $hoy): Collection
    {
        return DB::table('membresias.membresia_condiciones_historial as h')
            ->join('membresias.membresias as m', 'm.id', '=', 'h.membresia_id')
            ->join('clientes.deportistas as d', 'd.id', '=', 'm.deportista_id')
            ->join('personas.personas as p', 'p.id', '=', 'd.persona_id')
            ->join('membresias.membresia_periodos as per', function ($join): void {
                $join->on('per.membresia_id', '=', 'm.id')
                    ->whereRaw('per.numero_periodo = (SELECT MAX(x.numero_periodo) FROM membresias.membresia_periodos x WHERE x.membresia_id = m.id)');
            })
            ->where('h.accion', 'RENOVACION_AUTOMATICA')
            ->whereRaw(FechaNegocio::diaSql('h.registrado_at') . ' = ?', [$hoy])
            ->whereNotNull('m.sede_id')
            ->orderBy('p.nombres')
            ->get(['m.sede_id', 'm.codigo_contrato', 'p.nombres', 'p.apellidos', 'per.fecha_inicio', 'per.fecha_fin', 'per.precio'])
            ->map(fn ($r) => (object) ['sede_id' => (int) $r->sede_id, 'texto' => sprintf('%s — %s — %s al %s — $%s',
                $this->nombre($r), $r->codigo_contrato, $this->fecha($r->fecha_inicio), $this->fecha($r->fecha_fin), number_format((float) $r->precio, 2))]);
    }

    /**
     * Contratos con renovación automática que debían renovarse y no se renovaron:
     * el motivo es el mismo que daría la renovación manual. Incluye los que
     * vencieron en la última semana con la renovación automática encendida.
     */
    public function renovacionesNoRealizadas(string $hoy): Collection
    {
        $limite = Carbon::parse($hoy)->addDays(7)->toDateString();
        $base = DB::table('membresias.membresias as m')
            ->join('membresias.planes as pl', 'pl.id', '=', 'm.plan_id')
            ->join('clientes.deportistas as d', 'd.id', '=', 'm.deportista_id')
            ->join('personas.personas as p', 'p.id', '=', 'd.persona_id')
            ->where('m.renovacion_automatica', true)
            ->whereNotNull('m.cantidad_periodos_contratados')
            ->whereNotNull('m.sede_id')
            ->whereRaw("COALESCE(pl.tipo_producto, 'MEMBRESIA') <> 'PASE_DIARIO'");

        $pendientes = (clone $base)
            ->whereIn('m.estado', ['ACTIVA', 'CONGELADA', 'PENDIENTE_PAGO'])
            ->whereBetween('m.fecha_fin', [$hoy, $limite])
            ->orderBy('m.fecha_fin')
            ->get(['m.id', 'm.sede_id', 'm.estado', 'm.codigo_contrato', 'm.fecha_fin', 'p.nombres', 'p.apellidos'])
            ->map(function ($r) {
                $motivo = match ($r->estado) {
                    'CONGELADA' => 'contrato congelado',
                    'PENDIENTE_PAGO' => 'tiene pagos pendientes',
                    default => $this->motivoRenovacion((int) $r->id),
                };

                return $motivo === null ? null : (object) ['sede_id' => (int) $r->sede_id,
                    'texto' => sprintf('%s — %s — vence %s — %s', $this->nombre($r), $r->codigo_contrato, $this->fecha($r->fecha_fin), $motivo)];
            })->filter();

        $vencidas = (clone $base)
            ->where('m.estado', 'VENCIDA')
            ->whereRaw("m.fecha_fin + (COALESCE(m.dias_gracia, 0) * INTERVAL '1 day') >= ?", [Carbon::parse($hoy)->subDays(7)->toDateString()])
            ->orderBy('m.fecha_fin')
            ->get(['m.sede_id', 'm.codigo_contrato', 'm.fecha_fin', 'p.nombres', 'p.apellidos'])
            ->map(fn ($r) => (object) ['sede_id' => (int) $r->sede_id,
                'texto' => sprintf('%s — %s — venció %s con la renovación automática encendida: requiere nueva membresía',
                    $this->nombre($r), $r->codigo_contrato, $this->fecha($r->fecha_fin))]);

        return $pendientes->concat($vencidas)->values();
    }

    /** Ventas de cuotas que el proceso diario emitió hoy (pendientes de cobro). */
    public function ventasEmitidas(string $hoy): Collection
    {
        return DB::table('ventas.ventas as v')
            ->join('membresias.membresias as m', 'm.id', '=', 'v.membresia_id')
            ->join('clientes.deportistas as d', 'd.id', '=', 'v.cliente_id')
            ->join('personas.personas as p', 'p.id', '=', 'd.persona_id')
            ->leftJoin('cuentas_cobrar.cuentas as c', 'c.venta_id', '=', 'v.id')
            ->where('v.origen_tipo', 'MEMBRESIA_CUOTA_PROGRAMADA')
            ->where('v.generado_por_tipo', 'SISTEMA')
            ->whereRaw(FechaNegocio::diaSql('v.fecha_venta') . ' = ?', [$hoy])
            ->whereNotNull('m.sede_id')
            ->orderBy('p.nombres')
            ->get(['m.sede_id', 'm.codigo_contrato', 'v.numero', 'v.total', 'c.fecha_vencimiento', 'p.nombres', 'p.apellidos'])
            ->map(fn ($r) => (object) ['sede_id' => (int) $r->sede_id, 'texto' => sprintf('%s — %s — %s — $%s, vence %s',
                $this->nombre($r), $r->codigo_contrato, $r->numero, number_format((float) $r->total, 2), $this->fecha($r->fecha_vencimiento))]);
    }

    /** Membresías cuyo último período termina en 7 días, y las que vencieron ayer. */
    public function porVencerYVencidas(string $hoy): Collection
    {
        $limite = Carbon::parse($hoy)->addDays(7)->toDateString();
        $ayer = Carbon::parse($hoy)->subDay()->toDateString();
        $base = DB::table('membresias.membresias as m')
            ->join('membresias.planes as pl', 'pl.id', '=', 'm.plan_id')
            ->join('clientes.deportistas as d', 'd.id', '=', 'm.deportista_id')
            ->join('personas.personas as p', 'p.id', '=', 'd.persona_id')
            ->whereNotNull('m.sede_id')
            ->whereRaw("COALESCE(pl.tipo_producto, 'MEMBRESIA') <> 'PASE_DIARIO'");

        $porVencer = (clone $base)
            ->whereIn('m.estado', ['ACTIVA', 'CONGELADA', 'PENDIENTE_PAGO'])
            ->whereBetween('m.fecha_fin', [$hoy, $limite])
            ->orderBy('m.fecha_fin')
            ->get(['m.sede_id', 'm.codigo_contrato', 'm.fecha_fin', 'm.renovacion_automatica', 'p.nombres', 'p.apellidos'])
            ->map(fn ($r) => (object) ['sede_id' => (int) $r->sede_id, 'texto' => sprintf('Vence %s: %s — %s — %s',
                $this->fecha($r->fecha_fin), $this->nombre($r), $r->codigo_contrato,
                $r->renovacion_automatica ? 'con renovación automática' : 'sin renovación automática')]);

        $vencidasAyer = (clone $base)
            ->where('m.estado', 'VENCIDA')
            ->whereRaw("(m.fecha_fin + (COALESCE(m.dias_gracia, 0) * INTERVAL '1 day'))::date = ?", [$ayer])
            ->orderBy('p.nombres')
            ->get(['m.sede_id', 'm.codigo_contrato', 'm.fecha_fin', 'p.nombres', 'p.apellidos'])
            ->map(fn ($r) => (object) ['sede_id' => (int) $r->sede_id, 'texto' => sprintf('Venció: %s — %s — terminó %s',
                $this->nombre($r), $r->codigo_contrato, $this->fecha($r->fecha_fin))]);

        return $vencidasAyer->concat($porVencer)->values();
    }

    private function motivoRenovacion(int $membresiaId): ?string
    {
        try {
            $this->renovacion->previsualizar($membresiaId);

            return 'no se renovó (se reintenta mañana)';
        } catch (ValidationException $e) {
            return mb_strtolower(rtrim((string) collect($e->errors())->flatten()->first(), '.'));
        }
    }

    private function mensaje(Collection $filas): string
    {
        $lineas = $filas->take(self::MAX_LINEAS)->map(fn ($f) => '• ' . $f->texto);
        if ($filas->count() > self::MAX_LINEAS) {
            $lineas->push('… y ' . ($filas->count() - self::MAX_LINEAS) . ' más.');
        }

        return $lineas->implode("\n");
    }

    private function nombre(object $r): string
    {
        return trim(($r->nombres ?? '') . ' ' . ($r->apellidos ?? ''));
    }

    private function fecha(?string $valor): string
    {
        return $valor ? Carbon::parse($valor)->format('d/m/Y') : '—';
    }
}
