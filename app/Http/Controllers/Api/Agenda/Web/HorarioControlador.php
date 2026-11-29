<?php

namespace App\Http\Controllers\Api\Agenda\Web;

use App\Http\Controllers\Controller;
use App\Services\Agenda\HorarioServicio;
use App\Services\Agenda\PoliticaReservaSemanal;
use App\Services\Agenda\ReservaSemanalServicio;
use App\Services\Configuracion\EstadoCatalogoServicio;
use App\Services\Seguridad\AlcanceOperativoService;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Horarios de servicio.
 */
class HorarioControlador extends Controller
{
    use RespondeAgenda;

    public function __construct(
        private readonly HorarioServicio $horarios,
    ) {
    }

    public function horarios(Request $request)
    {
        $resultado = $this->horarios->listarHorarios($request->all());
        return $this->respuestaPaginada('Horarios consultados.', $resultado, $this->metaFiltros());
    }

    public function guardarHorario(Request $request, ?int $id = null)
    {
        $datos = $request->validate([
            'nombre' => 'required|string|max:150',
            'servicio_id' => 'required|exists:pgsql.servicios.servicios,id',
            'sede_id' => 'nullable|exists:pgsql.institucional.sedes,id_sede',
            'sede_ids' => 'nullable|array|min:1|max:1',
            'sede_ids.*' => 'required|distinct|exists:pgsql.institucional.sedes,id_sede',
            'dia_semana' => 'nullable|string|in:LUNES,MARTES,MIERCOLES,JUEVES,VIERNES,SABADO,DOMINGO',
            'dias_semana' => 'nullable|array|min:1',
            'dias_semana.*' => 'required|distinct|string|in:LUNES,MARTES,MIERCOLES,JUEVES,VIERNES,SABADO,DOMINGO',
            'hora_inicio' => 'required|date_format:H:i',
            'hora_fin' => 'required|date_format:H:i|after:hora_inicio',
            'capacidad' => 'required|integer|min:1|max:500',
            'entrenador_id' => 'nullable|integer|exists:pgsql.entrenamiento.entrenadores,id',
            'activo' => 'boolean',
        ]);

        $servicio = DB::table('servicios.servicios')->where('id', $datos['servicio_id'])->first();
        if ($servicio && (int) $datos['capacidad'] > (int) $servicio->capacidad_base) {
            throw ValidationException::withMessages([
                'capacidad' => "La capacidad del horario no puede superar el cupo base del servicio ({$servicio->capacidad_base}).",
            ]);
        }

        $sedeIds = $datos['sede_ids'] ?? (isset($datos['sede_id']) ? [$datos['sede_id']] : []);
        $diasSemana = $datos['dias_semana'] ?? (isset($datos['dia_semana']) ? [$datos['dia_semana']] : []);

        if (empty($sedeIds) || empty($diasSemana)) {
            return ApiResponse::error('Selecciona una sede y al menos un día para guardar el horario.', [], 422);
        }

        if (count(array_unique(array_map('intval', $sedeIds))) !== 1) {
            throw ValidationException::withMessages([
                'sede_ids' => 'Cada bloque de horario debe pertenecer a una sola sede. Crea otro bloque para una sede diferente.',
            ]);
        }

        $sedeId = (int) $sedeIds[0];
        foreach ($diasSemana as $dia) {
            $duplicado = DB::table('agenda.horarios_servicio')
                ->where('servicio_id', (int) $datos['servicio_id'])
                ->where('sede_id', $sedeId)
                ->where('dia_semana', $dia)
                ->where('hora_inicio', $datos['hora_inicio'])
                ->where('hora_fin', $datos['hora_fin'])
                ->where('activo', true)
                ->when($id, fn ($q) => $q->where('horario_bloque_id', '!=', $id))
                ->exists();

            if ($duplicado) {
                throw ValidationException::withMessages([
                    'dias_semana' => "Ya existe este servicio en la sede seleccionada el {$dia} de {$datos['hora_inicio']} a {$datos['hora_fin']}.",
                ]);
            }
        }

        if (! empty($datos['entrenador_id'])) {
            $this->horarios->validarEntrenador((int) $datos['entrenador_id'], $sedeId, $diasSemana, $datos['hora_inicio'], $datos['hora_fin']);
        }

        unset($datos['sede_id'], $datos['sede_ids'], $datos['dia_semana'], $datos['dias_semana']);
        $horario = $this->horarios->guardarHorarioBloque($datos, [$sedeId], $diasSemana, $id);

        return ApiResponse::exito('Horario guardado correctamente.', (array) $horario, [], $id ? 200 : 201);
    }

    /** Entrenadores cuyo horario cubre el turno (para el selector del formulario). */
    public function entrenadoresDisponibles(Request $request)
    {
        $datos = $request->validate([
            'sede_id' => 'required|integer|exists:pgsql.institucional.sedes,id_sede',
            'dias_semana' => 'required|array|min:1',
            'dias_semana.*' => 'required|string|in:LUNES,MARTES,MIERCOLES,JUEVES,VIERNES,SABADO,DOMINGO',
            'hora_inicio' => 'required|date_format:H:i',
            'hora_fin' => 'required|date_format:H:i|after:hora_inicio',
        ]);

        return ApiResponse::exito('Entrenadores disponibles consultados.', $this->horarios->entrenadoresQueCubren(
            (int) $datos['sede_id'], $datos['dias_semana'], $datos['hora_inicio'], $datos['hora_fin'],
        ));
    }

    public function detalleHorario(int $id)
    {
        return ApiResponse::exito('Detalle del horario consultado.', $this->horarios->listarDetalleHorarioBloque($id));
    }

    public function desactivarHorario(int $id)
    {
        $horario = $this->horarios->desactivarHorarioBloque($id);
        return ApiResponse::exito('Horario desactivado correctamente.', (array) $horario);
    }

    public function eliminarHorario(int $id)
    {
        $horario = $this->horarios->eliminarHorarioBloque($id);
        return ApiResponse::exito('Horario eliminado correctamente.', (array) $horario);
    }
}
