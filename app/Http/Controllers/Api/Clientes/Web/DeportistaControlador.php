<?php

namespace App\Http\Controllers\Api\Clientes\Web;

use App\Http\Controllers\Controller;
use App\Services\Clientes\DeportistaServicio;
use App\Services\Clientes\TutorServicio;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeportistaControlador extends Controller
{
    protected DeportistaServicio $deportistaServicio;

    public function __construct(DeportistaServicio $deportistaServicio)
    {
        $this->deportistaServicio = $deportistaServicio;
    }

    public function index(Request $request)
    {
        // Solo el directorio de Clientes pide tutores; los selectores de
        // deportistas del resto del sistema nunca los reciben.
        if ($request->boolean('incluir_tutores')) {
            $directorio = app(TutorServicio::class)->directorio($request->all());
            $paginador = $directorio['paginador'];

            return ApiResponse::exito('Clientes consultados', $paginador->items(), [
                'pagina_actual' => $paginador->currentPage(),
                'por_pagina' => $paginador->perPage(),
                'total' => $paginador->total(),
                'ultima_pagina' => $paginador->lastPage(),
                'opciones_filtro' => $directorio['opciones_filtro'],
            ]);
        }

        $porPagina = $request->input('per_page', 15);
        $pagina = $request->input('page', 1);
        $busqueda = $request->input('busqueda');
        $cedula = $request->input('cedula');
        $nombres = $request->input('nombres');
        $telefono = $request->input('telefono');
        $sede = $request->input('sede');
        $estado = $request->input('estado');

        $deportistas = DB::table('clientes.deportistas')
            ->leftJoin('personas.personas as p', 'clientes.deportistas.persona_id', '=', 'p.id')
            ->leftJoin('seguridad.users', 'clientes.deportistas.usuario_id', '=', 'seguridad.users.id')
            ->leftJoin('institucional.sedes', 'clientes.deportistas.sede_principal_id', '=', 'institucional.sedes.id_sede')
            ->select(
                'clientes.deportistas.*',
                'p.identificacion as cedula',
                'p.nombres',
                'p.apellidos',
                'p.nombre_completo as name',
                'p.nombre_completo as usuario_nombre',
                'p.email as usuario_email',
                'institucional.sedes.nombre as sede_nombre'
            );

        if (!empty($busqueda)) {
            $busqueda = mb_strtolower($busqueda);
            $deportistas->where(function ($q) use ($busqueda) {
                $q->whereRaw('LOWER(clientes.deportistas.codigo_deportista) LIKE ?', ["%{$busqueda}%"])
                  ->orWhereRaw('LOWER(COALESCE(p.nombre_completo, seguridad.users.name)) LIKE ?', ["%{$busqueda}%"])
                  ->orWhereRaw('LOWER(COALESCE(p.nombres, seguridad.users.nombres)) LIKE ?', ["%{$busqueda}%"])
                  ->orWhereRaw('LOWER(COALESCE(p.apellidos, seguridad.users.apellidos)) LIKE ?', ["%{$busqueda}%"])
                  ->orWhereRaw('LOWER(COALESCE(p.identificacion, seguridad.users.cedula)) LIKE ?', ["%{$busqueda}%"])
                  ->orWhereRaw('LOWER(COALESCE(p.email, seguridad.users.email)) LIKE ?', ["%{$busqueda}%"])
                  ->orWhereRaw('LOWER(clientes.deportistas.telefono) LIKE ?', ["%{$busqueda}%"]);
            });
        }

        $this->aplicarFiltro($deportistas, 'p.identificacion', $cedula);
        $this->aplicarFiltro($deportistas, 'clientes.deportistas.telefono', $telefono);
        $this->aplicarFiltro($deportistas, 'institucional.sedes.nombre', $sede);
        $this->aplicarFiltro($deportistas, 'clientes.deportistas.estado', $estado);

        if (!empty($nombres)) {
            $valores = is_array($nombres) ? $nombres : [$nombres];
            $deportistas->where(function ($q) use ($valores) {
                foreach ($valores as $valor) {
                    $texto = mb_strtolower($valor);
                    $q->orWhereRaw('LOWER(COALESCE(p.nombre_completo, seguridad.users.name)) LIKE ?', ["%{$texto}%"])
                      ->orWhereRaw("LOWER(CONCAT(COALESCE(seguridad.users.nombres, ''), ' ', COALESCE(seguridad.users.apellidos, ''))) LIKE ?", ["%{$texto}%"]);
                }
            });
        }

        $paginador = $deportistas
            ->orderBy('clientes.deportistas.created_at', 'desc')
            ->paginate($porPagina, ['*'], 'page', $pagina);

        return ApiResponse::exito('Clientes consultados', $paginador->items(), [
            'pagina_actual' => $paginador->currentPage(),
            'por_pagina' => $paginador->perPage(),
            'total' => $paginador->total(),
            'ultima_pagina' => $paginador->lastPage(),
            'opciones_filtro' => $this->opcionesFiltro(),
        ]);
    }

    public function diagnosticoIdentidad(Request $request, $id)
    {
        if (! ctype_digit((string) $id)) {
            return response()->json(['mensaje' => 'Identificador inválido.'], 404);
        }

        $cliente = DB::table('clientes.deportistas as d')
            ->leftJoin('personas.personas as p', 'p.id', '=', 'd.persona_id')
            ->leftJoin('seguridad.users as u', 'u.id', '=', 'd.usuario_id')
            ->where('d.id', (int) $id)
            ->first(['d.id', 'd.persona_id', 'd.usuario_id', 'p.identificacion', 'u.persona_id as usuario_persona_id']);

        if (! $cliente) {
            return response()->json(['mensaje' => 'Cliente no encontrado.'], 404);
        }

        $identificacion = trim((string) ($cliente->identificacion ?? ''));
        $coincidencias = $identificacion === '' ? collect() :
            DB::table('personas.personas')
                ->whereRaw('LOWER(TRIM(identificacion)) = LOWER(TRIM(?))', [$identificacion])
                ->orderBy('id')->get(['id']);

        // Diagnóstico de solo lectura: comparar todos los perfiles con el mismo documento.
        // No exponer correo, documento ni notas clínicas en la respuesta.
        $perfiles = $coincidencias->isEmpty() ? collect() :
            DB::table('clientes.deportistas as d')
                ->whereIn('d.persona_id', $coincidencias->pluck('id')->all())
                ->orderBy('d.id')
                ->get(['d.id', 'd.persona_id', 'd.usuario_id', 'd.estado', 'd.sede_principal_id', 'd.codigo_deportista']);

        $relaciones = [];
        foreach ($perfiles as $perfil) {
            $idCliente = (int) $perfil->id;
            $relaciones[] = [
                'cliente_id' => $idCliente,
                'persona_id' => (int) $perfil->persona_id,
                'usuario_id' => $perfil->usuario_id,
                'estado' => $perfil->estado,
                'sede_principal_id' => $perfil->sede_principal_id,
                'codigo_deportista' => $perfil->codigo_deportista,
                'membresias' => DB::table('membresias.membresias')->where('deportista_id', $idCliente)->count(),
                'valoraciones' => DB::table('clientes.valoracion_registros')->where('deportista_id', $idCliente)->count(),
            ];
        }

        $resultado = [
            'perfiles_coincidentes' => $relaciones,
            'requiere_revision_manual' => $coincidencias->count() > 1 || $perfiles->count() > 1,
            'cliente_id' => (int) $cliente->id,
            'persona_id' => $cliente->persona_id,
            'usuario_id' => $cliente->usuario_id,
            'persona_existente' => $cliente->persona_id !== null && $cliente->identificacion !== null,
            'documento_registrado' => $identificacion !== '',
            'coincidencias_documento' => $coincidencias->count(),
            'persona_ids_coincidentes' => $coincidencias->pluck('id')->all(),
            'usuario_consistente' => $cliente->usuario_id === null
                ? null
                : ((int) $cliente->usuario_persona_id === (int) $cliente->persona_id),
        ];

        return ApiResponse::exito('Diagnóstico de identidad consultado.', $resultado);
    }

    public function store(Request $request)
    {
        $validados = $this->validarDatosCliente($request);
        if (! $request->boolean('confirmar_duplicado')) {
            $this->avisarPosibleDuplicado(trim(($validados['persona']['nombres'] ?? '') . ' ' . ($validados['persona']['apellidos'] ?? '')));
        }
        $validados['codigo_deportista'] = app(\App\Services\Clientes\CodigoClienteServicio::class)->generar();

        if (! empty($validados['usuario_id'])) {
            $this->validarRolDeportista((int) $validados['usuario_id']);
        }

        $validados['usuario_id'] = $validados['usuario_id'] ?? null;
        if ($validados['usuario_id']) {
            $usuario = DB::table('seguridad.users')->where('id', $validados['usuario_id'])->first(['persona_id']);
            $documento = trim((string) ($validados['persona']['identificacion'] ?? ''));
            $persona = $documento !== ''
                ? DB::table('personas.personas')->whereRaw('LOWER(TRIM(identificacion)) = LOWER(TRIM(?))', [$documento])->first(['id'])
                : null;
            if (! $usuario?->persona_id || ! $persona || (int) $usuario->persona_id !== (int) $persona->id) {
                throw ValidationException::withMessages([
                    'usuario_id' => 'El usuario seleccionado debe pertenecer a la misma persona identificada. Registra el cliente y crea su acceso desde Usuarios si todavía no tiene cuenta.',
                ]);
            }
        }
        $deportista = $this->deportistaServicio->crear($validados);

        return ApiResponse::exito('Cliente creado correctamente.', (array) $deportista, [], 201);
    }

    /**
     * Antes de registrar un cliente se avisa si ya existe otro con el mismo nombre (sin
     * distinguir tildes, mayúsculas ni espacios). Solo se guarda si se confirma que es otra persona.
     */
    private function avisarPosibleDuplicado(string $nombre): void
    {
        $normalizar = "regexp_replace(translate(lower(trim(%s)), 'áéíóúüñ', 'aeiouun'), '\\s+', ' ', 'g')";
        $clave = preg_replace('/\s+/u', ' ', strtr(mb_strtolower(trim($nombre)), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']));
        if ($clave === '') {
            return;
        }
        $existentes = DB::table('clientes.deportistas as d')
            ->join('personas.personas as p', 'p.id', '=', 'd.persona_id')
            ->whereRaw(sprintf($normalizar, 'p.nombre_completo') . ' = ?', [$clave])
            ->orderBy('d.id')
            ->get(['d.codigo_deportista', 'd.estado', 'p.nombre_completo', 'p.identificacion']);
        if ($existentes->isNotEmpty()) {
            $lista = $existentes->map(fn ($e) => "{$e->nombre_completo} (código {$e->codigo_deportista}, "
                . mb_strtolower((string) $e->estado) . ($e->identificacion ? ", cédula {$e->identificacion}" : ', sin cédula') . ')')->implode('; ');
            throw ValidationException::withMessages([
                'posible_duplicado' => "Ya existe un cliente con ese nombre: {$lista}. Si es la misma persona, búscala y usa su ficha; si es otra persona, confirma para registrarla.",
            ]);
        }
    }

    public function show($id)
    {
        if (! is_numeric($id)) {
            return response()->json(['mensaje' => 'Identificador de cliente inválido.'], 404);
        }

        $deportista = $this->deportistaServicio->obtenerDeportistaConRelaciones((int) $id);
        
        if (!$deportista) {
            return response()->json(['mensaje' => 'Cliente no encontrado'], 404);
        }

        // Una sola fuente comercial para ficha del cliente y asignaciones de entrenador.
        $membresias = DB::table('membresias.membresias as m')
            ->join('membresias.planes as p', 'm.plan_id', '=', 'p.id')
            ->leftJoin('membresias.plan_modalidades as modalidad', 'm.modalidad_id', '=', 'modalidad.id')
            ->where('m.deportista_id', (int) $id)
            ->select(
                'm.*',
                DB::raw("(SELECT v.id IS NOT NULL AND v.estado <> 'ANULADA' FROM membresias.membresia_periodos mp LEFT JOIN ventas.ventas v ON v.id = mp.venta_id WHERE mp.membresia_id = m.id ORDER BY mp.numero_periodo DESC LIMIT 1) as uso_con_venta"),
                'p.nombre as plan_nombre',
                'p.requiere_entrenador',
                'p.tipo_producto',
                'modalidad.nombre as modalidad_nombre',
                'modalidad.dias_por_semana as modalidad_dias_por_semana',
                'modalidad.usos_por_semana as modalidad_usos_por_semana',
                'modalidad.uso_ilimitado as modalidad_uso_ilimitado',
                'modalidad.tipo_duracion as modalidad_tipo_duracion',
                'modalidad.duracion as modalidad_duracion'
            )
            ->orderByDesc('m.fecha_inicio')
            ->get();

        // El Perfil integral debe enseñar el contrato histórico, nunca
        // reinterpretar el precio/duración con el catálogo actualizado.
        $membresias = $membresias->map(function ($m): object {
            $condiciones = $m->condiciones_contratadas
                ? json_decode((string) $m->condiciones_contratadas, true)
                : null;
            $m->condiciones_contratadas = $condiciones;
            if (is_array($condiciones)) {
                $m->plan_nombre = $condiciones['plan_nombre'] ?? $m->plan_nombre;
                $m->modalidad_nombre = $condiciones['modalidad_nombre'] ?? $m->modalidad_nombre;
                $m->modalidad_tipo_duracion = $condiciones['tipo_duracion'] ?? $m->modalidad_tipo_duracion;
                $m->modalidad_duracion = $condiciones['duracion'] ?? $m->modalidad_duracion;
            }
            return $m;
        });
        $cuotas = DB::table('membresias.membresia_cuotas as c')
            ->leftJoin('ventas.ventas as v', 'v.id', '=', 'c.venta_id')
            ->whereIn('c.membresia_id', $membresias->pluck('id')->all())
            ->orderBy('c.numero_cuota')
            ->get([
                'c.id', 'c.membresia_id', 'c.numero_cuota', 'c.periodo_id',
                'c.monto', 'c.fecha_vencimiento', 'c.fecha_programada_emision',
                'c.estado', 'c.venta_id', 'v.estado as venta_estado',
                DB::raw("(SELECT COALESCE(SUM(p.monto), 0) FROM ventas.pagos p WHERE p.venta_id = c.venta_id AND p.estado = 'CONFIRMADO') as monto_pagado"),
            ])->groupBy('membresia_id');
        // Períodos y cuotas reales: la edición nunca recalcula un contrato
        // histórico a partir de las modalidades/precios actuales.
        // Con la venta de cada período: la web distingue renovaciones pagadas, por cobrar o sin venta.
        $periodos = DB::table('membresias.membresia_periodos as mp')
            ->leftJoin('ventas.ventas as v', 'v.id', '=', 'mp.venta_id')
            ->whereIn('mp.membresia_id', $membresias->pluck('id')->all())
            ->orderBy('mp.numero_periodo')
            ->get(['mp.id', 'mp.membresia_id', 'mp.numero_periodo', 'mp.fecha_inicio', 'mp.fecha_fin', 'mp.precio', 'mp.estado',
                'mp.venta_id', 'v.numero as venta_numero', 'v.estado as venta_estado', 'v.total as venta_total'])
            ->groupBy('membresia_id');

        $historial = DB::table('membresias.membresia_condiciones_historial as h')
            ->leftJoin('seguridad.users as autor', 'autor.id', '=', 'h.usuario_id')
            ->whereIn('h.membresia_id', $membresias->pluck('id')->all())
            ->orderBy('h.version')
            ->get(['h.id', 'h.membresia_id', 'h.version', 'h.accion',
                'h.condiciones', 'h.motivo', 'h.registrado_at', 'autor.name as autor_nombre'])
            ->groupBy('membresia_id');

        // La ficha integral debe entregar la misma configuración persistida que
        // el detalle individual de Membresías. Sin estos datos la edición
        // pierde sedes secundarias y no precarga el beneficio comercial.
        $sedesAutorizadas = DB::table('membresias.membresia_sedes as ms')
            ->join('institucional.sedes as s', 's.id_sede', '=', 'ms.sede_id')
            ->whereIn('ms.membresia_id', $membresias->pluck('id')->all())
            ->where('ms.activo', true)
            ->orderByDesc('ms.es_principal')->orderBy('s.nombre')
            ->get(['ms.membresia_id', 'ms.sede_id', 'ms.es_principal', 'ms.activo',
                's.nombre as sede_nombre'])
            ->groupBy('membresia_id');

        $descuentosVigentes = DB::table('membresias.descuentos_deportistas')
            ->where('deportista_id', (int) $id)
            ->whereIn('plan_id', $membresias->pluck('plan_id')->unique()->all())
            ->where('activo', true)
            ->orderByDesc('fecha_inicio')->orderByDesc('id')
            ->get(['id', 'plan_id', 'modalidad_id', 'sede_id', 'tipo', 'valor', 'motivo',
                'fecha_inicio', 'fecha_fin']);

        foreach ($membresias as $membresia) {
            $membresia->sedes_habilitadas = $sedesAutorizadas
                ->get($membresia->id, collect())->values();
            $membresia->descuento_vigente = $descuentosVigentes->first(fn ($descuento) =>
                (int) $descuento->plan_id === (int) $membresia->plan_id
                && (int) ($descuento->modalidad_id ?? 0) === (int) ($membresia->modalidad_id ?? 0)
            );
            $membresia->cuotas = $cuotas->get($membresia->id, collect())->values();
            $membresia->periodos = $periodos->get($membresia->id, collect())->values();
            $membresia->historial_condiciones = $historial->get($membresia->id, collect())
                ->map(function ($registro) {
                    $registro->condiciones = json_decode((string) $registro->condiciones, true);
                    return $registro;
                })->values();
        }

        $deportista->membresias = $membresias;

        return ApiResponse::exito('Cliente consultado.', (array) $deportista);
    }

    public function update(Request $request, $id)
    {
        if (! is_numeric($id)) {
            return response()->json(['mensaje' => 'Identificador de cliente inválido.'], 404);
        }

        $id = (int) $id;
        $deportista = DB::table('clientes.deportistas')->where('id', $id)->first();

        if (! $deportista) {
            return response()->json(['mensaje' => 'Cliente no encontrado'], 404);
        }

        $validados = $this->validarDatosCliente($request, (int) $id);

        if (! empty($validados['usuario_id'])) {
            $this->validarRolDeportista((int) $validados['usuario_id']);
        }

        $validados['persona_id'] = $deportista->persona_id;
        $validados['usuario_id'] = $deportista->usuario_id;
        $deportistaActualizado = $this->deportistaServicio->actualizar((int) $id, $validados);

        return ApiResponse::exito('Cliente actualizado correctamente.', (array) $deportistaActualizado);
    }

    private function validarDatosCliente(Request $request, ?int $id = null): array
    {
        $reglaPersonaUnica = $id
            ? 'unique:pgsql.clientes.deportistas,persona_id,' . $id . ',id'
            : 'unique:pgsql.clientes.deportistas,persona_id';
        $reglaUsuarioUnico = $id
            ? 'unique:pgsql.clientes.deportistas,usuario_id,' . $id . ',id'
            : 'unique:pgsql.clientes.deportistas,usuario_id';
        $reglaCodigoUnico = $id
            ? 'unique:pgsql.clientes.deportistas,codigo_deportista,' . $id . ',id'
            : 'unique:pgsql.clientes.deportistas,codigo_deportista';

        $validados = $request->validate([
            'persona' => 'required|array',
            'persona.tipo_identificacion' => 'nullable|string|max:30',
            'persona.identificacion' => 'nullable|string|max:50',
            'persona.nombres' => 'required|string|max:150',
            'persona.apellidos' => 'nullable|string|max:150',
            'persona.fecha_nacimiento' => 'nullable|date',
            'persona.genero' => 'nullable|string|max:30',
            'persona.telefono' => 'nullable|string|max:30',
            'persona.email' => 'nullable|email|max:190',
            'persona.direccion' => 'nullable|string',
            'persona.provincia_codigo' => ['nullable', 'regex:/^[0-9]{2}$/', 'exists:pgsql.geografia.provincias,codigo_dpa'],
            'persona.canton_codigo' => ['nullable', 'regex:/^[0-9]{4}$/', 'exists:pgsql.geografia.cantones,codigo_dpa'],
            'persona.parroquia_codigo' => ['nullable', 'regex:/^[0-9]{6}$/', 'exists:pgsql.geografia.parroquias,codigo_dpa'],
            'ubicacion' => 'nullable|array',
            'ubicacion.latitud' => 'required_with:ubicacion.longitud|nullable|numeric|between:-5.1,2',
            'ubicacion.longitud' => 'required_with:ubicacion.latitud|nullable|numeric|between:-92.1,-74',
            'ubicacion.referencia' => 'nullable|string|max:240',


            'persona_id' => ['nullable', 'exists:pgsql.personas.personas,id', $reglaPersonaUnica],
            'usuario_id' => ['nullable', 'exists:pgsql.seguridad.users,id', $reglaUsuarioUnico],
            'codigo_deportista' => [$id ? 'sometimes' : 'nullable', 'string', 'max:40', $reglaCodigoUnico],
            'fecha_nacimiento' => 'nullable|date',
            'genero' => 'nullable|string|max:20',
            'telefono' => 'nullable|string|max:30',
            'contacto_emergencia_nombre' => 'nullable|string|max:150',
            'contacto_emergencia_telefono' => 'nullable|string|max:30',
            'observaciones_medicas' => 'nullable|string',
            'sede_principal_id' => 'nullable|exists:pgsql.institucional.sedes,id_sede',
            'estado' => 'string|in:PROSPECTO,ACTIVO,INACTIVO,SUSPENDIDO',
            'tipo_cliente' => 'nullable|string|in:DEPORTISTA,DEPORTISTA_TUTOR',
            'requiere_representante_legal' => 'boolean',

            'representante_legal' => 'nullable|array',
            'representante_legal.persona_id' => 'nullable|integer|exists:pgsql.personas.personas,id',
            'representante_legal.tipo_identificacion' => 'nullable|string|max:30',
            'representante_legal.identificacion' => 'nullable|string|max:50',
            'representante_legal.nombres' => 'nullable|string|max:150',
            'representante_legal.apellidos' => 'nullable|string|max:150',
            'representante_legal.telefono' => 'nullable|string|max:30',
            'representante_legal.email' => 'nullable|email|max:190',
            'representante_legal.direccion' => 'nullable|string',
            'representante_legal.tipo_relacion' => 'nullable|string|in:REPRESENTANTE_LEGAL,MADRE,PADRE,TUTOR,OTRO',
            'representante_legal.responsable_pago' => 'boolean',
        ]);

        $provincia = $validados['persona']['provincia_codigo'] ?? null;
        $canton = $validados['persona']['canton_codigo'] ?? null;
        $parroquia = $validados['persona']['parroquia_codigo'] ?? null;
        if ($canton && (! $provincia || ! DB::table('geografia.cantones')
            ->where('codigo_dpa', $canton)->where('provincia_codigo', $provincia)->where('activo', true)->exists())) {
            throw ValidationException::withMessages(['persona.canton_codigo' => 'El cantón no pertenece a la provincia seleccionada.']);
        }
        if ($parroquia && (! $canton || ! DB::table('geografia.parroquias')
            ->where('codigo_dpa', $parroquia)->where('canton_codigo', $canton)->where('activo', true)->exists())) {
            throw ValidationException::withMessages(['persona.parroquia_codigo' => 'La parroquia no pertenece al cantón seleccionado.']);
        }
        if ($provincia && ! DB::table('geografia.provincias')->where('codigo_dpa', $provincia)->where('activo', true)->exists()) {
            throw ValidationException::withMessages(['persona.provincia_codigo' => 'Provincia inactiva o inexistente.']);
        }

        // El código es exclusivo del servidor: al editar se mantiene inmutable.
        if ($id !== null) {
            unset($validados['codigo_deportista']);
        }

        $validados['requiere_representante_legal'] = (bool) ($validados['requiere_representante_legal'] ?? false);

        $fechaNacimiento = $validados['persona']['fecha_nacimiento'] ?? null;
        $esMenor = $fechaNacimiento && $fechaNacimiento > now('America/Guayaquil')->subYears(18)->toDateString();
        if ($esMenor && ! $validados['requiere_representante_legal']) {
            throw ValidationException::withMessages([
                'representante_legal.persona_id' => 'El cliente es menor de edad: selecciona su tutor.',
            ]);
        }
        if ($esMenor && ($validados['tipo_cliente'] ?? null) === 'DEPORTISTA_TUTOR') {
            throw ValidationException::withMessages([
                'tipo_cliente' => 'Un menor de edad no puede registrarse como tutor.',
            ]);
        }

        if (($validados['tipo_cliente'] ?? null) === 'DEPORTISTA_TUTOR' && $validados['requiere_representante_legal']) {
            throw ValidationException::withMessages([
                'representante_legal.persona_id' => 'Un tutor no puede tener tutor.',
            ]);
        }

        if ($validados['requiere_representante_legal'] === true) {
            $representante = $validados['representante_legal'] ?? [];
            $nombre = trim((string) ($representante['nombres'] ?? ''));
            $apellidos = trim((string) ($representante['apellidos'] ?? ''));

            if (empty($representante['persona_id']) && $nombre === '' && $apellidos === '') {
                throw ValidationException::withMessages([
                    'representante_legal.persona_id' => 'Selecciona el tutor del cliente.',
                ]);
            }
        } else {
            unset($validados['representante_legal']);
        }

        return $validados;
    }

    private function validarRolDeportista(int $usuarioId): void
    {
        $rol = DB::table('seguridad.users')
            ->join('seguridad.cpu_userrole', 'seguridad.cpu_userrole.id_userrole', '=', 'seguridad.users.usr_tipo')
            ->where('seguridad.users.id', $usuarioId)
            ->value('seguridad.cpu_userrole.role');

        if ($rol !== 'DEPORTISTA') {
            throw ValidationException::withMessages([
                'usuario_id' => 'El usuario seleccionado debe tener el rol Deportista para poder registrarse como cliente.',
            ]);
        }
    }

    private function aplicarFiltro($query, string $columna, mixed $valor): void
    {
        if (empty($valor)) {
            return;
        }

        $valores = is_array($valor) ? array_filter($valor) : [$valor];

        if (empty($valores)) {
            return;
        }

        if (is_array($valor)) {
            $query->whereIn($columna, $valores);
            return;
        }

        $texto = mb_strtolower($valor);
        $query->whereRaw("LOWER({$columna}) LIKE ?", ["%{$texto}%"]);
    }

    private function opcionesFiltro(): array
    {
        $base = DB::table('clientes.deportistas')
            ->leftJoin('personas.personas as p', 'clientes.deportistas.persona_id', '=', 'p.id')
            ->leftJoin('seguridad.users', 'clientes.deportistas.usuario_id', '=', 'seguridad.users.id')
            ->leftJoin('institucional.sedes', 'clientes.deportistas.sede_principal_id', '=', 'institucional.sedes.id_sede');

        return [
            'cedula' => (clone $base)
                ->whereNotNull('p.identificacion')
                ->distinct()
                ->orderBy('p.identificacion')
                ->pluck('p.identificacion')
                ->values(),
            'nombres' => (clone $base)
                ->whereNotNull('p.nombre_completo')
                ->distinct()
                ->orderBy('p.nombre_completo')
                ->pluck('p.nombre_completo')
                ->values(),
            'telefono' => (clone $base)
                ->whereNotNull('clientes.deportistas.telefono')
                ->distinct()
                ->orderBy('clientes.deportistas.telefono')
                ->pluck('clientes.deportistas.telefono')
                ->values(),
            'sede' => (clone $base)
                ->whereNotNull('institucional.sedes.nombre')
                ->distinct()
                ->orderBy('institucional.sedes.nombre')
                ->pluck('institucional.sedes.nombre')
                ->values(),
        ];
    }
}
