<?php

namespace App\Services\Membresias;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Renovación manual del calendario contractual: un período/cuota nuevo sobre
 * el MISMO contrato. No emite ventas ni cobra aquí: EmisionCuotasServicio
 * es el único responsable de generar comprobantes cuando corresponda.
 */
final class RenovacionContratoProgramadoServicio
{
    /**
     * La continuidad siempre inicia un día después del último período real.
     * Permite probar fechas sin depender de una base PostgreSQL.
     */
    public static function calcularProximoPeriodo(string $finActual, string $tipo, int $duracion): array
    {
        if (! in_array($tipo, ['DIAS', 'SEMANAS', 'MESES', 'ANIOS'], true) || $duracion < 1) {
            throw new \InvalidArgumentException('Duración de contrato no válida.');
        }
        $inicio = CarbonImmutable::parse($finActual)->addDay();
        $fin = match ($tipo) {
            'DIAS' => $inicio->addDays($duracion)->subDay(),
            'SEMANAS' => $inicio->addWeeks($duracion)->subDay(),
            'MESES' => $inicio->addMonthsNoOverflow($duracion)->subDay(),
            'ANIOS' => $inicio->addYears($duracion)->subDay(),
        };
        return ['fecha_inicio' => $inicio->toDateString(), 'fecha_fin' => $fin->toDateString()];
    }

    /** Días después del vencimiento en que un contrato vencido todavía se puede renovar. */
    public const DIAS_RENOVAR_VENCIDA = 60;

    /** Días que puede esperar el período nuevo después del fin del actual. */
    public const DIAS_MAX_HUECO = 60;

    /**
     * Con $vencidaDesde ('SIGUIENTE' o 'HOY') previsualiza la renovación de un contrato
     * VENCIDO hace pocos días: el período nuevo empieza al día siguiente del fin (sin
     * huecos) o hoy (sin cobrar los días que no vino).
     *
     * $fechaInicio permite elegir otro inicio, con estas reglas: nunca antes del día siguiente
     * al fin (esos días ya están cubiertos), como máximo DIAS_MAX_HUECO días después y, en un
     * contrato vencido, no después de hoy. Si queda un hueco, esos días no se cobran ni dan
     * acceso, y el día de pago pasa a ser el del nuevo inicio.
     */
    public function previsualizar(int $id, bool $bloquear = false, ?string $vencidaDesde = null, ?string $fechaInicio = null): array
    {
        $consulta = DB::table('membresias.membresias')->where('id', $id);
        $m = $bloquear ? $consulta->lockForUpdate()->first() : $consulta->first();
        if (! $m) {
            throw ValidationException::withMessages(['membresia_id' => 'Membresía no encontrada.']);
        }
        if ($m->cantidad_periodos_contratados === null) {
            throw ValidationException::withMessages([
                'membresia_id' => 'Esta membresía usa el proceso de renovación tradicional.',
            ]);
        }
        $vencida = $vencidaDesde !== null;
        if ($vencida && $m->estado !== 'VENCIDA') {
            throw ValidationException::withMessages([
                'membresia_id' => 'Solo se renueva así un contrato vencido; este está '.mb_strtolower(str_replace('_', ' ', (string) $m->estado)).'.',
            ]);
        }
        if (! $vencida && $m->estado !== 'ACTIVA') {
            throw ValidationException::withMessages([
                'membresia_id' => 'Para renovar, la membresía debe estar activa. Primero reactiva cualquier congelación vigente.',
            ]);
        }
        if ($vencida && DB::table('membresias.membresias')->where('deportista_id', $m->deportista_id)->where('id', '<>', $id)
            ->whereIn('estado', ['ACTIVA', 'CONGELADA', 'PENDIENTE_PAGO'])->exists()) {
            throw ValidationException::withMessages([
                'membresia_id' => 'El cliente ya tiene otra membresía vigente; no se renueva este contrato vencido.',
            ]);
        }
        if (DB::table('membresias.membresia_suspensiones')->where('membresia_id', $id)
            ->whereIn('estado', ['PROGRAMADA', 'VIGENTE'])->exists()) {
            throw ValidationException::withMessages([
                'membresia_id' => 'Resuelve las congelaciones programadas o vigentes antes de renovar.',
            ]);
        }
        $condiciones = json_decode((string) ($m->condiciones_contratadas ?? ''), true);
        if (! is_array($condiciones) || ! ($condiciones['renovable'] ?? false)) {
            throw ValidationException::withMessages([
                'membresia_id' => 'El contrato original no autoriza renovaciones. Se requiere una nueva contratación.',
            ]);
        }
        $tipo = $condiciones['tipo_duracion'] ?? null;
        $duracion = (int) ($condiciones['duracion'] ?? 0);
        if (! in_array($tipo, ['DIAS', 'SEMANAS', 'MESES', 'ANIOS'], true) || $duracion < 1) {
            throw ValidationException::withMessages(['membresia_id' => 'Duración histórica del contrato no válida.']);
        }
        $ultimo = DB::table('membresias.membresia_periodos')
            ->where('membresia_id', $id)->orderByDesc('numero_periodo');
        $ultimo = $bloquear ? $ultimo->lockForUpdate()->first() : $ultimo->first();
        // Los períodos cancelados (meses anulados con historial) conservan su número pero ya no
        // cuentan como contratados.
        $cancelados = DB::table('membresias.membresia_periodos')->where('membresia_id', $id)->where('estado', 'CANCELADA')->count();
        if (! $ultimo || (int) $ultimo->numero_periodo !== (int) $m->cantidad_periodos_contratados + $cancelados) {
            throw ValidationException::withMessages([
                'membresia_id' => 'El calendario de períodos no coincide con el contrato. Revisa el historial antes de renovar.',
            ]);
        }
        if ((int) $ultimo->numero_periodo >= 36) {
            throw ValidationException::withMessages([
                'membresia_id' => 'Alcanzó 36 períodos. Realiza una nueva contratación con condiciones actualizadas.',
            ]);
        }
        if (substr((string) $m->fecha_fin, 0, 10) !== substr((string) $ultimo->fecha_fin, 0, 10)) {
            throw ValidationException::withMessages([
                'membresia_id' => 'La vigencia no coincide con el último período. Revisa la compensación por congelación.',
            ]);
        }

        // La primera renovación se autoriza en los últimos 45 días del
        // contrato original. Las siguientes pueden quedar programadas en
        // secuencia, sin activar ni cobrar anticipadamente sus períodos.
        $hoy = CarbonImmutable::today('America/Guayaquil');
        $finActual = CarbonImmutable::parse($ultimo->fecha_fin);
        $esContinuacionProgramada = (bool) ($ultimo->renovacion_manual ?? false);
        if ($vencida) {
            if ($finActual->greaterThanOrEqualTo($hoy) || $finActual->lessThan($hoy->subDays(self::DIAS_RENOVAR_VENCIDA))) {
                throw ValidationException::withMessages([
                    'membresia_id' => 'Solo se renueva un contrato vencido en los '.self::DIAS_RENOVAR_VENCIDA.' días siguientes a su fin; después se asigna una membresía nueva.',
                ]);
            }
        } elseif ((! $esContinuacionProgramada && ($finActual->lessThan($hoy) || $finActual->greaterThan($hoy->addDays(45))))
            || ($esContinuacionProgramada && $finActual->lessThan($hoy))) {
            throw ValidationException::withMessages([
                'membresia_id' => 'La primera renovación requiere estar en los últimos 45 días; las continuaciones deben programarse antes de su vencimiento.',
            ]);
        }
        // Bloquear hasta conciliar cualquier venta emitida del contrato.
        $cuotas = DB::table('membresias.membresia_cuotas')
            ->where('membresia_id', $id)->orderBy('numero_cuota');
        $cuotas = $bloquear ? $cuotas->lockForUpdate()->get() : $cuotas->get();
        // Una cuota anulada cuyo período se canceló (p. ej. un mes cobrado por error y anulado
        // con historial) ya no forma parte del contrato: no cuenta ni bloquea la renovación.
        $periodosCancelados = DB::table('membresias.membresia_periodos')
            ->where('membresia_id', $id)->where('estado', 'CANCELADA')->pluck('id')->all();
        $cuotas = $cuotas->reject(fn ($c) => $c->estado === 'ANULADA' && in_array($c->periodo_id, $periodosCancelados))->values();
        if ($cuotas->count() !== (int) $m->cantidad_periodos_contratados
            || $cuotas->pluck('periodo_id')->unique()->count() !== $cuotas->count()) {
            throw ValidationException::withMessages([
                'cuotas' => 'Las cuotas no coinciden con los períodos pactados. Solicita conciliación.',
            ]);
        }
        // La contratación original debe estar pagada. Una renovación
        // futura puede continuar PROGRAMADA, sin venta, y no se cobra por
        // adelantado. Solo se permite esa excepción para períodos marcados
        // como renovaciones y cuya emisión todavía no corresponde.
        $periodosPorId = DB::table('membresias.membresia_periodos')
            ->where('membresia_id', $id)->get()->keyBy('id');
        foreach ($cuotas as $cuota) {
            if ($cuota->estado === 'ANULADA') {
                throw ValidationException::withMessages(['cuotas' => 'Existe una cuota anulada; requiere revisión.']);
            }
            $periodoCuota = $periodosPorId->get($cuota->periodo_id);
            if (! $periodoCuota || (int) $periodoCuota->numero_periodo !== (int) $cuota->numero_cuota) {
                throw ValidationException::withMessages(['cuotas' => 'La cuota no coincide con su período contractual.']);
            }
            if (! $cuota->venta_id) {
                if ((bool) ($periodoCuota->renovacion_manual ?? false)
                    && $cuota->estado === 'PROGRAMADA'
                    && substr((string) $cuota->fecha_programada_emision, 0, 10) > $hoy->toDateString()
                    && substr((string) $periodoCuota->fecha_inicio, 0, 10) > $hoy->toDateString()) {
                    continue;
                }
                throw ValidationException::withMessages([
                    'cuotas' => 'Las cuotas originales o exigibles deben estar emitidas y pagadas antes de renovar.',
                ]);
            }
            $venta = DB::table('ventas.ventas')->where('id', $cuota->venta_id)->first();
            if (! $venta || $venta->estado !== 'PAGADA') {
                throw ValidationException::withMessages([
                    'cuotas' => 'Existen ventas sin pago completo. Revisa Ventas y Cartera antes de renovar.',
                ]);
            }
        }

        // Inicio natural: el día siguiente al fin. Se puede elegir otro hacia adelante.
        $natural = $finActual->addDay();
        $maximo = $natural->addDays(self::DIAS_MAX_HUECO);
        if ($vencida && $maximo->greaterThan($hoy)) {
            $maximo = $hoy;
        }
        if ($fechaInicio === null && $vencida && $vencidaDesde === 'HOY') {
            $fechaInicio = $hoy->toDateString();
        }
        $elegido = $fechaInicio ? CarbonImmutable::parse($fechaInicio)->startOfDay() : $natural;
        if ($elegido->lessThan($natural)) {
            throw ValidationException::withMessages(['fecha_inicio' => 'El nuevo período no puede empezar antes del '
                .$natural->format('d/m/Y').': hasta el '.$finActual->format('d/m/Y').' ya está cubierto.']);
        }
        if ($elegido->greaterThan($maximo)) {
            throw ValidationException::withMessages(['fecha_inicio' => $vencida
                ? 'Un contrato vencido se renueva con inicio hasta hoy ('.$hoy->format('d/m/Y').').'
                : 'El nuevo período puede empezar como máximo el '.$maximo->format('d/m/Y').' ('.self::DIAS_MAX_HUECO
                    .' días después del fin). Si el cliente tardará más, congela el contrato o asígnale una membresía nueva.']);
        }
        $diasSinCubrir = (int) $natural->diffInDays($elegido);
        $proximo = self::calcularProximoPeriodo($elegido->subDay()->toDateString(), $tipo, $duracion);
        $inicio = CarbonImmutable::parse($proximo['fecha_inicio']);
        $fin = CarbonImmutable::parse($proximo['fecha_fin']);
        $diaPago = (int) ($m->dia_pago ?: ($condiciones['dia_pago'] ?? 0));
        // Con hueco el cliente empieza un ciclo nuevo: paga al iniciar y su día de pago pasa a ser ese.
        if ($diasSinCubrir > 0) {
            $diaPago = (int) $inicio->day;
        }
        $vencimiento = ContratoCuotasServicio::primeraFechaPagoPorDia($inicio->toDateString(), $diaPago);
        if ($vencimiento > $fin->toDateString()) {
            throw ValidationException::withMessages([
                'dia_pago' => 'El próximo día de pago queda fuera del período renovado. Requiere revisión comercial.',
            ]);
        }
        // Precio vigente del contrato (último período): incluye un cambio de precio registrado.
        $precio = round((float) ($ultimo->precio ?? 0), 2) ?: round((float) ($condiciones['precio_periodo'] ?? 0), 2);
        [$precio, $origenPrecio] = app(ContratoMembresiaServicio::class)->precioRenovacion($m, $precio, (float) ($ultimo->precio ?? 0));
        if ($precio <= 0) {
            throw ValidationException::withMessages([
                'precio' => 'El importe contractual histórico no es válido.',
            ]);
        }
        return [
            'confirmable' => true,
            'membresia_id' => $id,
            'codigo_contrato' => $m->codigo_contrato,
            'periodo_anterior' => (int) $ultimo->numero_periodo,
            'periodo_actual' => (int) $ultimo->numero_periodo,
            'numero_periodo_nuevo' => (int) $ultimo->numero_periodo + 1,
            'vigencia_actual' => $finActual->toDateString(),
            'fecha_inicio' => $inicio->toDateString(),
            'fecha_fin' => $fin->toDateString(),
            'fecha_emision' => $inicio->toDateString(),
            'fecha_vencimiento' => $vencimiento,
            'precio' => $precio,
            'precio_anterior' => round((float) ($ultimo->precio ?? 0), 2),
            'origen_precio' => $origenPrecio,
            'dia_pago' => $diaPago,
            'tipo_duracion' => $tipo,
            'duracion' => $duracion,
            'estado_cuota' => 'PROGRAMADA',
            'vencida' => $vencida,
            'dias_sin_cubrir' => $diasSinCubrir,
            'fecha_inicio_minima' => $natural->toDateString(),
            'fecha_inicio_maxima' => $maximo->toDateString(),
            'mensaje' => 'La renovación queda programada a continuación del último período. No reemplaza el período vigente ni emite ventas anticipadas.',
        ];
    }

    public function registrar(int $id, ?int $usuarioId, string $accion = 'RENOVACION_MANUAL', string $motivo = 'Renovación manual del mismo contrato, sin venta anticipada.', ?string $fechaInicio = null): array
    {
        return DB::transaction(function () use ($id, $usuarioId, $accion, $motivo, $fechaInicio): array {
            $p = $this->previsualizar($id, true, null, $fechaInicio);
            if ($p['dias_sin_cubrir'] > 0) {
                $motivo .= ' Inicia el '.CarbonImmutable::parse($p['fecha_inicio'])->format('d/m/Y').': '
                    .$p['dias_sin_cubrir'].' días sin cubrir que no se cobran; día de pago '.$p['dia_pago'].'.';
            }
            $ahora = now();
            $periodoId = DB::table('membresias.membresia_periodos')->insertGetId([
                'membresia_id' => $id,
                'numero_periodo' => $p['numero_periodo_nuevo'],
                'fecha_inicio' => $p['fecha_inicio'],
                'fecha_fin' => $p['fecha_fin'],
                'precio' => $p['precio'],
                'estado' => 'PROGRAMADO',
                'renovacion_manual' => true,
                'venta_id' => null,
                'generado_at' => $ahora,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
            $cuotaId = DB::table('membresias.membresia_cuotas')->insertGetId([
                'membresia_id' => $id,
                'periodo_id' => $periodoId,
                'numero_cuota' => $p['numero_periodo_nuevo'],
                'monto' => $p['precio'],
                'fecha_programada_emision' => $p['fecha_emision'],
                'fecha_vencimiento' => $p['fecha_vencimiento'],
                'estado' => 'PROGRAMADA',
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
            DB::table('membresias.membresias')->where('id', $id)->update([
                'cantidad_periodos_contratados' => $p['numero_periodo_nuevo'] - DB::table('membresias.membresia_periodos')
                    ->where('membresia_id', $id)->where('estado', 'CANCELADA')->count(),
                'fecha_fin' => $p['fecha_fin'],
                'dia_pago' => $p['dia_pago'],
                'updated_at' => $ahora,
            ]);
            app(DescuentoDeportistaServicio::class)->continuarEnPeriodo($periodoId, $usuarioId);
            app(ContratoMembresiaServicio::class)->registrarPrecioRenovado($id, (int) $p['numero_periodo_nuevo'],
                (float) $p['precio_anterior'], (float) $p['precio'], (string) $p['origen_precio']);
            // El snapshot de condiciones pactadas es INMUTABLE. La ampliación
            // vive en periodos/cuotas e historial comercial, no altera el original.
            app(HistorialComercialMembresiaServicio::class)->registrarContrato(
                $id, $accion, $p + [
                    'periodo_id' => $periodoId, 'cuota_id' => $cuotaId,
                    'usuario_id' => $usuarioId, 'fecha_fin_anterior' => $p['vigencia_actual'],
                    'fecha_fin_nueva' => $p['fecha_fin'],
                ], $motivo
            );
            return $p + ['periodo_id' => $periodoId, 'cuota_id' => $cuotaId];
        });
    }

    /**
     * Renueva un contrato VENCIDO hace pocos días sobre el mismo contrato: agrega el período
     * siguiente, vuelve a poner el contrato en curso, opcionalmente enciende la renovación
     * automática y emite enseguida la venta del período (ya empezó), que queda en Ventas para
     * cobrarla. El contrato queda en Pendiente de pago hasta que se cobre, como cualquier
     * período emitido. Todo queda en el historial con el motivo y el usuario.
     */
    public function renovarVencida(int $id, string $desde, bool $renovacionAutomatica, string $motivo, int $usuarioId, ?string $fechaInicio = null): array
    {
        return DB::transaction(function () use ($id, $desde, $renovacionAutomatica, $motivo, $usuarioId, $fechaInicio): array {
            $p = $this->previsualizar($id, true, $desde, $fechaInicio);
            $m = DB::table('membresias.membresias')->where('id', $id)->first();
            $ahora = now();

            // El período, la cuota y el historial se registran igual que una renovación manual;
            // registrar() exige contrato activo, así que primero se reabre.
            DB::table('membresias.membresias')->where('id', $id)->update([
                'estado' => 'ACTIVA',
                'estado_id' => DB::table('configuracion.estados_catalogo')->where('entidad', 'MEMBRESIA')
                    ->where('valor_interno', 'ACTIVA')->value('id'),
                'renovacion_automatica' => $renovacionAutomatica || (bool) $m->renovacion_automatica,
                'dia_pago' => $p['dia_pago'],
                'updated_at' => $ahora,
            ]);
            $periodoId = DB::table('membresias.membresia_periodos')->insertGetId([
                'membresia_id' => $id, 'numero_periodo' => $p['numero_periodo_nuevo'],
                'fecha_inicio' => $p['fecha_inicio'], 'fecha_fin' => $p['fecha_fin'], 'precio' => $p['precio'],
                'estado' => 'PROGRAMADO', 'renovacion_manual' => true, 'venta_id' => null,
                'generado_at' => $ahora, 'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
            $cuotaId = DB::table('membresias.membresia_cuotas')->insertGetId([
                'membresia_id' => $id, 'periodo_id' => $periodoId, 'numero_cuota' => $p['numero_periodo_nuevo'],
                'monto' => $p['precio'], 'fecha_programada_emision' => $p['fecha_emision'],
                'fecha_vencimiento' => $p['fecha_vencimiento'], 'estado' => 'PROGRAMADA',
                'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
            DB::table('membresias.membresias')->where('id', $id)->update([
                'cantidad_periodos_contratados' => $p['numero_periodo_nuevo'] - DB::table('membresias.membresia_periodos')
                    ->where('membresia_id', $id)->where('estado', 'CANCELADA')->count(),
                'fecha_fin' => $p['fecha_fin'],
                'updated_at' => $ahora,
            ]);
            app(DescuentoDeportistaServicio::class)->continuarEnPeriodo($periodoId, $usuarioId);
            app(ContratoMembresiaServicio::class)->registrarPrecioRenovado($id, (int) $p['numero_periodo_nuevo'],
                (float) $p['precio_anterior'], (float) $p['precio'], (string) $p['origen_precio']);

            $dia = fn ($f) => CarbonImmutable::parse($f)->format('d/m/Y');
            $texto = 'Renovación de contrato vencido el '.$dia($p['vigencia_actual']).': nuevo período del '
                .$dia($p['fecha_inicio']).' al '.$dia($p['fecha_fin'])
                .($p['dias_sin_cubrir'] > 0 ? ' ('.$p['dias_sin_cubrir'].' días sin cubrir que no se cobran; día de pago '.$p['dia_pago'].')' : '')
                .($renovacionAutomatica && ! $m->renovacion_automatica ? '. Renovación automática encendida' : '')
                .'. Motivo: '.trim($motivo);
            app(HistorialComercialMembresiaServicio::class)->registrarContrato($id, 'RENOVACION_VENCIDA', $p + [
                'periodo_id' => $periodoId, 'cuota_id' => $cuotaId, 'usuario_id' => $usuarioId,
                'fecha_fin_anterior' => $p['vigencia_actual'], 'fecha_fin_nueva' => $p['fecha_fin'],
                'desde' => $desde, 'renovacion_automatica' => $renovacionAutomatica,
            ], $texto);

            // El período ya empezó: su venta se emite ahora, igual que el proceso diario.
            $ventaId = app(EmisionCuotasServicio::class)->emitirPorFecha($cuotaId);
            $venta = $ventaId ? DB::table('ventas.ventas')->where('id', $ventaId)->first(['id', 'numero', 'total', 'estado']) : null;

            return $p + ['periodo_id' => $periodoId, 'cuota_id' => $cuotaId, 'venta' => $venta,
                'estado_membresia' => DB::table('membresias.membresias')->where('id', $id)->value('estado')];
        });
    }

    /**
     * Anula una renovación que todavía no empieza ni tiene venta. Ese período programado es un
     * borrador del sistema: se retira con su cuota y los descuentos que se le copiaron, para que
     * el contrato vuelva a su fin anterior y pueda renovarse de nuevo. Lo anulado queda completo
     * en el historial del contrato (movimiento "Renovación anulada" con su motivo) y en auditoría.
     * Opcionalmente apaga la renovación automática para que el sistema no la vuelva a programar.
     */
    public function anular(int $id, int $periodoId, string $motivo, bool $apagarRenovacion, ?int $usuarioId): array
    {
        return DB::transaction(function () use ($id, $periodoId, $motivo, $apagarRenovacion, $usuarioId): array {
            $m = DB::table('membresias.membresias')->where('id', $id)->lockForUpdate()->first();
            $periodo = DB::table('membresias.membresia_periodos')->where('id', $periodoId)->where('membresia_id', $id)->lockForUpdate()->first();
            if (! $m || ! $periodo) {
                $yaAnulada = DB::table('membresias.membresia_movimientos')->where('membresia_id', $id)->where('tipo', 'RENOVACION_ANULADA')
                    ->whereRaw("(detalle->>'periodo_id')::bigint = ?", [$periodoId])->exists();
                throw ValidationException::withMessages(['periodo' => $yaAnulada ? 'Esta renovación ya fue anulada.' : 'La renovación no pertenece a esta membresía.']);
            }
            $ultimo = (int) DB::table('membresias.membresia_periodos')->where('membresia_id', $id)->max('numero_periodo');
            // Un cobro anticipado aún sin pagar, de un período que no empieza, se anula con la renovación.
            $ventaAnticipada = null;
            if ($periodo->venta_id && $periodo->estado === 'PROGRAMADO'
                && substr((string) $periodo->fecha_inicio, 0, 10) > now('America/Guayaquil')->toDateString()) {
                $venta = DB::table('ventas.ventas')->where('id', $periodo->venta_id)->lockForUpdate()->first();
                $conPagos = DB::table('ventas.pagos')->where('venta_id', $periodo->venta_id)->where('estado', 'CONFIRMADO')->exists();
                if ($venta && $venta->estado === 'PENDIENTE' && ! $conPagos) {
                    $ventaAnticipada = $venta;
                } elseif ($venta) {
                    throw ValidationException::withMessages(['periodo' => 'Esta renovación ya está cobrada: para devolverla, anula primero el cobro en Ventas.']);
                }
            }
            if ($periodo->estado !== 'PROGRAMADO' || ($periodo->venta_id && ! $ventaAnticipada) || (int) $periodo->numero_periodo !== $ultimo) {
                throw ValidationException::withMessages(['periodo' => $periodo->venta_id
                    ? 'Esta renovación ya tiene venta emitida: anula primero la venta en Ventas.'
                    : 'Solo se puede anular la última renovación, mientras está programada y sin venta.']);
            }
            $anterior = DB::table('membresias.membresia_periodos')->where('membresia_id', $id)
                ->where('numero_periodo', '<', $periodo->numero_periodo)->orderByDesc('numero_periodo')->first();
            if (DB::table('membresias.membresia_reprogramaciones')->where('periodo_id', $periodo->id)->exists()) {
                throw ValidationException::withMessages(['periodo' => 'Esta renovación tiene reprogramaciones registradas; requiere revisión.']);
            }
            if (! $anterior) {
                throw ValidationException::withMessages(['periodo' => 'El primer período del contrato no es una renovación.']);
            }
            $ahora = now();
            $nota = trim($motivo);

            $cuota = DB::table('membresias.membresia_cuotas')->where('periodo_id', $periodo->id)->first();
            if ($cuota && ! $ventaAnticipada && ($cuota->estado !== 'PROGRAMADA' || $cuota->venta_id)) {
                throw ValidationException::withMessages(['periodo' => 'La cuota de esta renovación ya se emitió: anula primero la venta en Ventas.']);
            }
            if ($ventaAnticipada) {
                $observacion = 'Anulada con la renovación del período ' . $periodo->numero_periodo . ': ' . trim($motivo);
                DB::table('ventas.ventas')->where('id', $ventaAnticipada->id)->update(app(\App\Services\Configuracion\EstadoCatalogoServicio::class)->aplicar([
                    'estado' => 'ANULADA',
                    'observaciones' => trim(($ventaAnticipada->observaciones ? $ventaAnticipada->observaciones . ' ' : '') . $observacion),
                    'updated_at' => $ahora,
                ], 'VENTA'));
                DB::table('ventas.comprobantes')->where('venta_id', $ventaAnticipada->id)->update(['estado' => 'ANULADO', 'updated_at' => $ahora]);
                app(\App\Services\CuentasCobrar\CarteraServicio::class)->sincronizarVenta((int) $ventaAnticipada->id);
                $cuentaId = DB::table('cuentas_cobrar.cuentas')->where('venta_id', $ventaAnticipada->id)->value('id');
                if ($cuentaId) {
                    DB::table('cuentas_cobrar.compromisos_pago')->where('cuenta_id', $cuentaId)->where('estado', 'PENDIENTE')
                        ->update(['estado' => 'CANCELADO', 'updated_at' => $ahora]);
                }
            }
            $copias = DB::table('membresias.descuentos_deportistas')->where('membresia_periodo_id', $periodo->id)->get();
            // Los descuentos copiados a este período se retiran; el original vuelve a cubrir sin fin
            // si la renovación lo había cerrado al fin del período anterior.
            foreach ($copias as $copia) {
                if ($copia->descuento_origen_id) {
                    DB::table('membresias.descuentos_deportistas')->where('id', $copia->descuento_origen_id)
                        ->whereDate('fecha_fin', substr((string) $anterior->fecha_fin, 0, 10))
                        ->update(['fecha_fin' => null, 'updated_at' => $ahora]);
                }
            }
            DB::table('membresias.descuentos_deportistas')->where('membresia_periodo_id', $periodo->id)->delete();
            DB::table('membresias.membresia_cuotas')->where('periodo_id', $periodo->id)->delete();
            DB::table('membresias.membresia_periodos')->where('id', $periodo->id)->delete();
            $descuentosAnulados = $copias->pluck('id')->all();

            $cambios = [
                'fecha_fin' => $anterior->fecha_fin,
                'cantidad_periodos_contratados' => max(1, (int) $m->cantidad_periodos_contratados - 1),
                'updated_at' => $ahora,
            ];
            if ($apagarRenovacion && $m->renovacion_automatica) {
                $cambios['renovacion_automatica'] = false;
            }
            DB::table('membresias.membresias')->where('id', $id)->update($cambios);

            $detalle = [
                'periodo_id' => (int) $periodo->id, 'numero_periodo' => (int) $periodo->numero_periodo,
                'fecha_inicio' => substr((string) $periodo->fecha_inicio, 0, 10), 'fecha_fin' => substr((string) $periodo->fecha_fin, 0, 10),
                'precio' => (float) $periodo->precio, 'fecha_fin_restaurada' => substr((string) $anterior->fecha_fin, 0, 10),
                'descuentos_retirados' => $descuentosAnulados, 'cuota' => $cuota,
                'renovacion_automatica_apagada' => isset($cambios['renovacion_automatica']),
                'venta_anulada' => $ventaAnticipada?->numero,
            ];
            DB::table('membresias.membresia_movimientos')->insert([
                'membresia_id' => $id, 'tipo' => 'RENOVACION_ANULADA', 'estado' => 'CONFIRMADO',
                'fecha_efectiva' => now('America/Guayaquil')->toDateString(), 'motivo' => $nota,
                'usuario_id' => $usuarioId, 'autorizado_por' => $usuarioId,
                'detalle' => json_encode($detalle, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
            if (isset($cambios['renovacion_automatica'])) {
                DB::table('membresias.membresia_movimientos')->insert([
                    'membresia_id' => $id, 'tipo' => 'CONFIGURAR_CONTRATO', 'estado' => 'CONFIRMADO',
                    'fecha_efectiva' => now('America/Guayaquil')->toDateString(),
                    'motivo' => 'Configuración del contrato: renovación automática activada → desactivada, al anular la renovación del período ' . $periodo->numero_periodo . '.',
                    'usuario_id' => $usuarioId, 'autorizado_por' => $usuarioId,
                    'detalle' => json_encode(['dias_gracia_anterior' => (int) $m->dias_gracia, 'dias_gracia_nuevo' => (int) $m->dias_gracia,
                        'renovacion_automatica_anterior' => true, 'renovacion_automatica_nueva' => false], JSON_THROW_ON_ERROR),
                    'created_at' => $ahora, 'updated_at' => $ahora,
                ]);
            }
            app(\App\Services\Auditoria\AuditoriaServicio::class)->registrar([
                'modulo' => 'gimnasio', 'tabla' => 'membresias.membresia_periodos', 'registro_id' => $periodo->id,
                'accion' => 'ANULAR_RENOVACION',
                'descripcion' => mb_substr("{$m->codigo_contrato}: renovación del período {$periodo->numero_periodo} anulada. {$nota}", 0, 255),
                'datos_antes' => ['periodo' => $periodo, 'cuota' => $cuota, 'descuentos' => $copias, 'fecha_fin' => $m->fecha_fin, 'renovacion_automatica' => (bool) $m->renovacion_automatica],
                'datos_despues' => $detalle,
            ]);

            return $detalle;
        });
    }
}
