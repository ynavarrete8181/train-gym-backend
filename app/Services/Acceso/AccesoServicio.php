<?php

namespace App\Services\Acceso;

use App\Services\Agenda\ReservaSemanalServicio;
use App\Services\Concerns\RegistraAuditoria;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AccesoServicio
{
    use RegistraAuditoria;

    private const TOLERANCIA_MINUTOS_ANTES = 15;

    /** Credencial QR emitida por la app móvil: temporal y de un solo uso. */
    public const TIPO_QR_APP = 'QR_APP';

    private const MINUTOS_QR_APP = 10;

    private const DIAS_SEMANA = ['DOMINGO', 'LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO'];

    /**
     * Nombre del cliente sin exigir usuario de app: la mayoría de clientes
     * solo existe como persona (igual que en Reservas y Entrenamiento).
     */
    private const NOMBRE_CLIENTE = 'COALESCE(personas_cliente.nombre_completo, seguridad.users.name, clientes.deportistas.codigo_deportista)';

    public function listarDispositivos(array $filtros) { return $this->listarSimple('acceso.dispositivos', $filtros, ['nombre', 'tipo', 'proveedor']); }
    public function guardarDispositivo(array $datos, ?int $id = null): object { return $this->guardar('acceso.dispositivos', $datos, $id); }

    public function listarCredenciales(array $filtros)
    {
        $query = DB::table('acceso.credenciales')
            ->join('clientes.deportistas', 'acceso.credenciales.cliente_id', '=', 'clientes.deportistas.id')
            ->leftJoin('seguridad.users', 'clientes.deportistas.usuario_id', '=', 'seguridad.users.id')
            ->leftJoin('personas.personas as personas_cliente', 'personas_cliente.id', '=', 'clientes.deportistas.persona_id')
            ->select('acceso.credenciales.*', DB::raw(self::NOMBRE_CLIENTE . ' as cliente_nombre'), DB::raw('COALESCE(personas_cliente.email, seguridad.users.email) as cliente_email'), 'clientes.deportistas.codigo_deportista');

        $this->buscar($query, $filtros['busqueda'] ?? null, ['acceso.credenciales.codigo', 'acceso.credenciales.tipo', self::NOMBRE_CLIENTE, 'clientes.deportistas.codigo_deportista']);
        $this->filtrarTexto($query, self::NOMBRE_CLIENTE, $filtros['cliente'] ?? null);
        $this->filtrarTexto($query, 'acceso.credenciales.tipo', $filtros['tipo'] ?? null);
        $this->filtrarTexto($query, 'acceso.credenciales.estado', $filtros['estado'] ?? null);

        return $query->orderByDesc('acceso.credenciales.created_at')->paginate($filtros['per_page'] ?? 5, ['*'], 'page', $filtros['page'] ?? 1);
    }

    public function guardarCredencial(array $datos, ?int $id = null): object
    {
        return $this->guardar('acceso.credenciales', $datos, $id);
    }

    /**
     * Emite un QR temporal (10 min, un solo uso) para el deportista autenticado
     * en la app. Invalida los QR de app anteriores que sigan activos. La
     * membresía se informa solo para mostrarla; la decisión real se toma al
     * validar el código en recepción (registrarEvento).
     */
    public function generarCredencialTemporalApp(int $clienteId): array
    {
        return DB::transaction(function () use ($clienteId): array {
            DB::table('acceso.credenciales')
                ->where('cliente_id', $clienteId)
                ->where('tipo', self::TIPO_QR_APP)
                ->where('estado', 'ACTIVA')
                ->update(['estado' => 'REEMPLAZADA', 'updated_at' => now()]);

            do {
                $codigo = 'RV-'.strtoupper(bin2hex(random_bytes(12)));
            } while (DB::table('acceso.credenciales')->where('codigo', $codigo)->exists());

            $inicio = now();
            $fin = $inicio->copy()->addMinutes(self::MINUTOS_QR_APP);

            DB::table('acceso.credenciales')->insert([
                'cliente_id' => $clienteId,
                'tipo' => self::TIPO_QR_APP,
                'codigo' => $codigo,
                'estado' => 'ACTIVA',
                'vigencia_inicio' => $inicio,
                'vigencia_fin' => $fin,
                'metadata' => json_encode(['origen' => 'APP', 'un_solo_uso' => true]),
                'created_at' => $inicio,
                'updated_at' => $inicio,
            ]);

            $membresia = DB::table('membresias.membresias as m')
                ->join('membresias.planes as p', 'p.id', '=', 'm.plan_id')
                ->leftJoin('institucional.sedes as s', 's.id_sede', '=', 'm.sede_id')
                ->where('m.deportista_id', $clienteId)
                ->where('m.estado', 'ACTIVA')
                ->whereDate('m.fecha_inicio', '<=', now('America/Guayaquil')->toDateString())
                ->whereDate('m.fecha_fin', '>=', now('America/Guayaquil')->toDateString())
                ->orderByRaw("CASE WHEN p.tipo_producto = 'MEMBRESIA' THEN 0 ELSE 1 END")
                ->orderByDesc('m.fecha_fin')
                ->first(['m.id', 'p.nombre', 's.nombre as sede_nombre', 'm.fecha_fin']);

            return [
                'codigo_qr' => $codigo,
                'vigencia_inicio' => $inicio->toIso8601String(),
                'vigencia_fin' => $fin->toIso8601String(),
                'vence_en_minutos' => self::MINUTOS_QR_APP,
                'membresia' => $membresia ? [
                    'id' => (int) $membresia->id,
                    'nombre' => $membresia->nombre,
                    'sede_nombre' => $membresia->sede_nombre,
                    'fecha_fin' => $membresia->fecha_fin ? substr((string) $membresia->fecha_fin, 0, 10) : null,
                ] : null,
            ];
        });
    }

    public function listarEventos(array $filtros)
    {
        $query = DB::table('acceso.eventos')
            ->leftJoin('acceso.dispositivos', 'acceso.eventos.dispositivo_id', '=', 'acceso.dispositivos.id')
            ->leftJoin('clientes.deportistas', 'acceso.eventos.cliente_id', '=', 'clientes.deportistas.id')
            ->leftJoin('seguridad.users', 'clientes.deportistas.usuario_id', '=', 'seguridad.users.id')
            ->leftJoin('personas.personas as personas_cliente', 'personas_cliente.id', '=', 'clientes.deportistas.persona_id')
            ->select('acceso.eventos.*', 'acceso.dispositivos.nombre as dispositivo_nombre', DB::raw(self::NOMBRE_CLIENTE . ' as cliente_nombre'), 'clientes.deportistas.codigo_deportista');

        $this->buscar($query, $filtros['busqueda'] ?? null, ['acceso.eventos.codigo_credencial', 'acceso.eventos.tipo_evento', 'acceso.eventos.resultado', self::NOMBRE_CLIENTE]);
        $this->filtrarTexto($query, self::NOMBRE_CLIENTE, $filtros['cliente'] ?? null);
        $this->filtrarTexto($query, 'acceso.eventos.tipo_evento', $filtros['tipo'] ?? null);
        $this->filtrarTexto($query, 'acceso.eventos.resultado', $filtros['resultado'] ?? null);

        return $query->orderByDesc('acceso.eventos.fecha_hora')->paginate($filtros['per_page'] ?? 5, ['*'], 'page', $filtros['page'] ?? 1);
    }

    public function registrarEvento(array $datos): object
    {
        return DB::transaction(function () use ($datos): object {
            $credencial = DB::table('acceso.credenciales')->where('codigo', $datos['codigo_credencial'] ?? '')->lockForUpdate()->first();
            $clienteId = $datos['cliente_id'] ?? $credencial?->cliente_id;
            $sedeId = ! empty($datos['sede_id']) ? (int) $datos['sede_id'] : null;
            if (! $sedeId && ! empty($datos['dispositivo_id'])) {
                $sedeDispositivo = DB::table('acceso.dispositivos')->where('id', $datos['dispositivo_id'])->value('sede_id');
                $sedeId = $sedeDispositivo ? (int) $sedeDispositivo : null;
            }
            $membresia = $clienteId ? $this->membresiaVigente((int) $clienteId, $sedeId) : null;
            [$resultado, $motivo] = $this->evaluarAcceso($credencial, $membresia, $clienteId ? (int) $clienteId : null, $sedeId);

            $eventoId = DB::table('acceso.eventos')->insertGetId([
                'dispositivo_id' => $datos['dispositivo_id'] ?? null,
                'cliente_id' => $clienteId,
                'credencial_id' => $credencial?->id,
                'membresia_id' => $membresia?->id,
                'codigo_credencial' => $datos['codigo_credencial'] ?? null,
                'fecha_hora' => now(),
                'tipo_evento' => $datos['tipo_evento'] ?? 'INGRESO',
                'resultado' => $resultado,
                'motivo' => $motivo,
                'payload_raw' => isset($datos['payload_raw']) ? json_encode($datos['payload_raw']) : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($credencial) {
                $cambios = ['ultimo_uso_at' => now(), 'updated_at' => now()];
                // El QR de la app es de un solo uso: se consume con el primer ingreso permitido.
                if ($credencial->tipo === self::TIPO_QR_APP && $resultado === 'PERMITIDO') {
                    $cambios['estado'] = 'USADA';
                }
                DB::table('acceso.credenciales')->where('id', $credencial->id)->update($cambios);
            }

            if ($resultado === 'PERMITIDO' && $clienteId) {
                $asistenciaId = DB::table('acceso.asistencias')->insertGetId([
                    'evento_id' => $eventoId,
                    'cliente_id' => $clienteId,
                    'membresia_id' => $membresia?->id,
                    'sede_id' => $sedeId,
                    'tipo' => $datos['tipo_evento'] ?? 'INGRESO',
                    'metodo' => 'CREDENCIAL',
                    'estado' => 'VALIDA',
                    'fecha_hora' => now(),
                    'observaciones' => $motivo,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                // Si tiene reserva a esta hora, queda como Asistió.
                if (($datos['tipo_evento'] ?? 'INGRESO') === 'INGRESO') {
                    app(ReservaSemanalServicio::class)->vincularAcceso((int) $clienteId, (int) $asistenciaId, $sedeId);
                }
            }

            return $this->obtenerEvento($eventoId);
        });
    }

    public function listarAsistencias(array $filtros)
    {
        $query = DB::table('acceso.asistencias')
            ->join('clientes.deportistas', 'acceso.asistencias.cliente_id', '=', 'clientes.deportistas.id')
            ->leftJoin('seguridad.users', 'clientes.deportistas.usuario_id', '=', 'seguridad.users.id')
            ->leftJoin('personas.personas as personas_cliente', 'personas_cliente.id', '=', 'clientes.deportistas.persona_id')
            ->leftJoin('institucional.sedes', 'acceso.asistencias.sede_id', '=', 'institucional.sedes.id_sede')
            ->select('acceso.asistencias.*', DB::raw(self::NOMBRE_CLIENTE . ' as cliente_nombre'), 'clientes.deportistas.codigo_deportista', 'institucional.sedes.nombre as sede_nombre');

        $this->buscar($query, $filtros['busqueda'] ?? null, [self::NOMBRE_CLIENTE, 'clientes.deportistas.codigo_deportista', 'acceso.asistencias.tipo', 'acceso.asistencias.estado']);
        $this->filtrarTexto($query, self::NOMBRE_CLIENTE, $filtros['cliente'] ?? null);
        $this->filtrarTexto($query, 'acceso.asistencias.tipo', $filtros['tipo'] ?? null);
        $this->filtrarTexto($query, 'acceso.asistencias.estado', $filtros['estado'] ?? null);

        return $query->orderByDesc('acceso.asistencias.fecha_hora')->paginate($filtros['per_page'] ?? 5, ['*'], 'page', $filtros['page'] ?? 1);
    }

    public function registrarAsistencia(array $datos): object
    {
        $id = DB::table('acceso.asistencias')->insertGetId($datos + ['created_at' => now(), 'updated_at' => now()]);
        return DB::table('acceso.asistencias')->where('id', $id)->first();
    }

    public function catalogos(): array
    {
        return [
            'clientes' => $this->clientes()
                ->orderBy('nombre')
                ->get(['clientes.deportistas.id', 'clientes.deportistas.codigo_deportista', DB::raw(self::NOMBRE_CLIENTE . ' as nombre')]),
            'dispositivos' => DB::table('acceso.dispositivos')->where('activo', true)->orderBy('nombre')->get(['id', 'nombre', 'tipo']),
            'sedes' => DB::table('institucional.sedes')->where('activo', true)->orderBy('nombre')->get(['id_sede as id', 'nombre']),
        ];
    }

    public function opcionesFiltro(): array
    {
        return [
            // Solo clientes (antes listaba todos los usuarios, personal incluido).
            'cliente' => $this->clientes()->selectRaw(self::NOMBRE_CLIENTE . ' as nombre')->distinct()->orderBy('nombre')->pluck('nombre')->values(),
            'dispositivo' => DB::table('acceso.dispositivos')->distinct()->orderBy('nombre')->pluck('nombre')->values(),
            'tipo_credencial' => DB::table('acceso.credenciales')->distinct()->orderBy('tipo')->pluck('tipo')->values(),
        ];
    }

    private function clientes()
    {
        return DB::table('clientes.deportistas')
            ->leftJoin('seguridad.users', 'clientes.deportistas.usuario_id', '=', 'seguridad.users.id')
            ->leftJoin('personas.personas as personas_cliente', 'personas_cliente.id', '=', 'clientes.deportistas.persona_id');
    }

    private function listarSimple(string $tabla, array $filtros, array $columnas)
    {
        $query = DB::table($tabla)->leftJoin('institucional.sedes', "{$tabla}.sede_id", '=', 'institucional.sedes.id_sede')->select("{$tabla}.*", 'institucional.sedes.nombre as sede_nombre');
        $this->buscar($query, $filtros['busqueda'] ?? null, $columnas);
        $this->filtrarTexto($query, "{$tabla}.nombre", $filtros['nombre'] ?? null);
        $this->filtrarBooleano($query, "{$tabla}.activo", $filtros['estado'] ?? null);
        return $query->orderBy("{$tabla}.nombre")->paginate($filtros['per_page'] ?? 5, ['*'], 'page', $filtros['page'] ?? 1);
    }

    private function membresiaVigente(int $clienteId, ?int $sedeId = null): ?object
    {
        return DB::table('membresias.membresias as m')
            ->when($sedeId, function ($query) use ($sedeId): void {
                $query->join('membresias.membresia_sedes as ms', function ($join) use ($sedeId): void {
                    $join->on('ms.membresia_id', '=', 'm.id')
                        ->where('ms.sede_id', '=', $sedeId)
                        ->where('ms.activo', '=', true);
                });
            })
            // El pase diario solo sirve en la sede donde se vendió.
            ->join('membresias.planes as p', 'p.id', '=', 'm.plan_id')
            ->where(function ($query) use ($sedeId): void {
                $query->where('p.tipo_producto', '!=', 'PASE_DIARIO');
                if ($sedeId) {
                    $query->orWhere('m.sede_id', $sedeId);
                }
            })
            ->where('m.deportista_id', $clienteId)
            ->where('m.estado', 'ACTIVA')
            ->whereDate('m.fecha_inicio', '<=', now('America/Guayaquil')->toDateString())
            ->whereDate('m.fecha_fin', '>=', now('America/Guayaquil')->toDateString())
            // Un hueco entre períodos (renovación con inicio posterior) no da acceso. Los contratos
            // sin períodos (proceso tradicional) siguen dependiendo solo de su vigencia.
            ->where(function ($query): void {
                $hoy = now('America/Guayaquil')->toDateString();
                $query->whereNotExists(fn ($q) => $q->from('membresias.membresia_periodos as mp0')->whereColumn('mp0.membresia_id', 'm.id'))
                    ->orWhereExists(fn ($q) => $q->from('membresias.membresia_periodos as mp1')->whereColumn('mp1.membresia_id', 'm.id')
                        ->where('mp1.estado', '<>', 'CANCELADA')->whereDate('mp1.fecha_inicio', '<=', $hoy)->whereDate('mp1.fecha_fin', '>=', $hoy));
            })
            ->orderByDesc('m.fecha_fin')
            ->select('m.*')
            ->first();
    }

    /**
     * Devuelve [resultado, motivo]. El resultado se mantiene en PERMITIDO/DENEGADO
     * (son los únicos valores que conoce el frontend); el motivo explica el porqué.
     */
    private function evaluarAcceso(?object $credencial, ?object $membresia, ?int $clienteId, ?int $sedeId = null): array
    {
        if (! $credencial) return ['DENEGADO', 'Acceso denegado: credencial no encontrada.'];
        if ($credencial->estado === 'USADA') return ['DENEGADO', 'Acceso denegado: el código QR ya fue utilizado.'];
        if ($credencial->estado === 'REEMPLAZADA') return ['DENEGADO', 'Acceso denegado: el código QR fue reemplazado por uno más reciente.'];
        if ($credencial->estado !== 'ACTIVA') return ['DENEGADO', 'Acceso denegado: credencial inactiva.'];
        if ($credencial->vigencia_inicio && now()->lessThan($credencial->vigencia_inicio)) return ['DENEGADO', 'Acceso denegado: credencial aún no vigente.'];
        if ($credencial->vigencia_fin && now()->greaterThan($credencial->vigencia_fin)) return ['DENEGADO', 'Acceso denegado: credencial vencida.'];
        if (! $membresia) return ['DENEGADO', $sedeId
            ? 'Acceso denegado: sin membresía vigente para esta sede.'
            : 'Acceso denegado: sin membresía vigente. Si tiene pase diario, indica la sede.'];
        if ($clienteId && $membresia && ! $this->dentroDeHorarioAsignado($clienteId, (int) $membresia->id, $sedeId)) {
            return ['DENEGADO', 'Acceso denegado: fuera del horario asignado con su entrenador.'];
        }
        return ['PERMITIDO', 'Acceso permitido con membresía vigente.'];
    }

    /**
     * Un cliente sin horario/entrenador asignado tiene acceso general (solo depende
     * de la membresía). Si tiene una o más asignaciones activas con horario, el
     * acceso debe caer dentro de alguno de esos bloques (con tolerancia de entrada
     * anticipada) el día actual.
     */
    private function dentroDeHorarioAsignado(int $clienteId, int $membresiaId, ?int $sedeId = null): bool
    {
        $asignaciones = DB::table('entrenamiento.asignaciones_entrenador_cliente as a')
            ->join('agenda.horarios_servicio as hs', function ($join): void {
                $join->on('hs.horario_bloque_id', '=', 'a.horario_bloque_id')
                    ->where('hs.activo', true);
            })
            ->where('a.deportista_id', $clienteId)
            ->where('a.membresia_id', $membresiaId)
            ->where('a.estado', 'ACTIVO')
            ->whereNotNull('a.horario_bloque_id')
            ->when($sedeId, function ($query) use ($sedeId): void {
                $query->where('a.sede_id', $sedeId)
                    ->where('hs.sede_id', $sedeId);
            })
            ->get(['hs.dia_semana', 'hs.hora_inicio', 'hs.hora_fin']);

        if ($asignaciones->isEmpty()) {
            return true;
        }

        $diaActual = self::DIAS_SEMANA[now()->dayOfWeek];
        $horaActual = now()->format('H:i:s');

        return $asignaciones->contains(function (object $horario) use ($diaActual, $horaActual): bool {
            if ($horario->dia_semana !== $diaActual) {
                return false;
            }
            $inicioConTolerancia = Carbon::createFromFormat('H:i:s', $horario->hora_inicio)
                ->subMinutes(self::TOLERANCIA_MINUTOS_ANTES)
                ->format('H:i:s');

            return $horaActual >= $inicioConTolerancia && $horaActual <= $horario->hora_fin;
        });
    }

    private function obtenerEvento(int $id): object
    {
        return DB::table('acceso.eventos')->where('id', $id)->first();
    }

    private function guardar(string $tabla, array $datos, ?int $id): object
    {
        $antes = $id ? DB::table($tabla)->where('id', $id)->first() : null;
        $datos['updated_at'] = now();
        if ($id) {
            DB::table($tabla)->where('id', $id)->update($datos);
            $despues = DB::table($tabla)->where('id', $id)->first();
            $this->auditar('acceso', $id ? 'ACTUALIZAR' : 'CREAR', $tabla, $id, $antes, $despues);
            return $despues;
        }
        $datos['created_at'] = now();
        $id = DB::table($tabla)->insertGetId($datos);
        $despues = DB::table($tabla)->where('id', $id)->first();
        $this->auditar('acceso', 'CREAR', $tabla, $id, null, $despues);
        return $despues;
    }

    private function buscar($query, ?string $busqueda, array $columnas): void
    {
        if (empty($busqueda)) return;
        $texto = mb_strtolower($busqueda);
        $query->where(function ($q) use ($columnas, $texto): void {
            foreach ($columnas as $columna) $q->orWhereRaw("LOWER({$columna}) LIKE ?", ["%{$texto}%"]);
        });
    }

    private function filtrarTexto($query, string $columna, mixed $valor): void
    {
        if (empty($valor)) return;
        is_array($valor) ? $query->whereIn(DB::raw($columna), array_filter($valor)) : $query->whereRaw("LOWER({$columna}) LIKE ?", ['%' . mb_strtolower($valor) . '%']);
    }

    private function filtrarBooleano($query, string $columna, mixed $valor): void
    {
        if ($valor === null || $valor === '') return;
        $booleanos = collect(is_array($valor) ? $valor : [$valor])->map(fn ($item) => filter_var($item, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE))->filter(fn ($item) => $item !== null)->values();
        if ($booleanos->isNotEmpty()) $query->whereIn($columna, $booleanos->all());
    }

    /** Asistencias de un cliente para su portal en la app (más reciente primero). */
    public function asistenciasDelCliente(int $clienteId): \Illuminate\Support\Collection
    {
        return DB::table('acceso.asistencias as a')
            ->leftJoin('institucional.sedes as s', 's.id_sede', '=', 'a.sede_id')
            ->where('a.cliente_id', $clienteId)->orderByDesc('a.fecha_hora')
            ->get(['a.id', 'a.fecha_hora', 'a.tipo', 'a.metodo', 'a.estado', 'a.observaciones', 's.nombre as sede']);
    }
}
