<?php

namespace App\Services\Ventas\Reportes\Exportaciones;

use App\Services\Reportes\Documentos\RecopilaReportePaginadoServicio;
use App\Services\Reportes\Documentos\ReporteExcelDocumentoServicio;
use App\Services\Ventas\Reportes\RenovacionesMembresiasServicio;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RenovacionesMembresiasExportacionServicio
{
    public function __construct(
        private readonly RenovacionesMembresiasServicio $reporte,
        private readonly ReporteExcelDocumentoServicio $documento,
        private readonly RecopilaReportePaginadoServicio $recopila,
    ) {}

    /** Mismo texto que la columna «Renovación» de la pantalla. */
    public static function situacion(object $i): string
    {
        $dia = fn ($f) => $f ? implode('/', array_reverse(explode('-', substr((string) $f, 0, 10)))) : '';
        $dinero = fn ($v) => '$' . number_format((float) $v, 2);

        return match ($i->situacion ?? '') {
            'RENOVADA' => 'Renovada del ' . $dia($i->proximo_inicio) . ' al ' . $dia($i->proximo_fin) . ' · '
                . (($i->proxima_venta_estado ?? '') === 'PAGADA' ? 'cobrada'
                    : ($i->proxima_venta ? 'por cobrar ' . $dinero($i->proximo_saldo ?? $i->proximo_monto)
                        : 'se cobra desde el ' . $dia($i->proximo_inicio) . ' (' . $dinero($i->proximo_monto) . ')')),
            'PROGRAMADA' => 'Se renueva sola la noche del ' . $dia($i->fecha_clave),
            'DEUDA' => 'No se renueva sola: ' . ((float) $i->deuda > 0 ? 'debe ' . $dinero($i->deuda) : 'tiene un período sin cobrar'),
            'MANUAL' => 'Renovar a mano antes del ' . $dia($i->fecha_fin),
            'CONGELADA' => 'Congelada: se renueva al reactivar',
            'VENCIDA' => 'Vencida el ' . $dia($i->fecha_fin) . ': requiere nueva membresía',
            default => '',
        };
    }

    public function excel(array $filtros, int $usuarioId): StreamedResponse
    {
        $items = $this->recopila->todos(fn ($params, $uid) => $this->reporte->consultar($params, $uid), $filtros, $usuarioId);
        $dia = fn ($f) => $f ? implode('/', array_reverse(explode('-', substr((string) $f, 0, 10)))) : '';
        $filas = collect($items)->map(fn ($i) => [
            $i->cliente ?? '',
            $i->telefono ?? '',
            trim(($i->codigo_contrato ?? '') . ' · ' . ($i->plan ?? ''), ' ·'),
            $dia($i->fecha_inicio ?? null) . ' al ' . $dia($i->fecha_fin ?? null),
            ($i->venta_actual_estado ?? '') === 'PAGADA' ? 'Pagado' : ($i->venta_actual ? 'Debe $' . number_format((float) $i->saldo_actual, 2) : 'Sin venta'),
            $i->tipo_renovacion ?? '',
            self::situacion($i),
            (float) ($i->deuda ?? 0),
            $i->sede ?? '',
        ])->all();

        return $this->documento->descargar(
            'renovaciones-membresias',
            'Renovaciones de membresías',
            'Qué contratos ya se renovaron, cuáles se renuevan solos y cuándo, y cuáles hay que renovar a mano.',
            ['Cliente', 'Teléfono', 'Contrato', 'Período actual', 'Pago del período', 'Renovación', 'Estado de la renovación', 'Deuda', 'Sede'],
            $filas,
            [],
            $usuarioId,
            ['TOTAL', '', '', '', '', '', '', fn (array $rows) => collect($rows)->sum(fn ($row) => (float) ($row[7] ?? 0)), ''],
        );
    }
}
