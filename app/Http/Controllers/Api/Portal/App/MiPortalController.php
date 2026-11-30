<?php

namespace App\Http\Controllers\Api\Portal\App;

use App\Http\Controllers\Controller;
use App\Services\Acceso\AccesoServicio;
use App\Services\Agenda\ReservaServicio;
use App\Services\Clientes\ValoracionServicio;
use App\Services\Entrenamiento\EntrenamientoServicio;
use App\Services\Equipo\AsignacionEntrenadorClienteServicio;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Portal del cliente en la app. No tiene reglas propias: junta lo que cada
 * módulo ya calcula para la web (Acceso, Agenda, Equipo, Clientes, Entrenamiento).
 */
class MiPortalController extends Controller
{
    public function __construct(
        private readonly AccesoServicio $acceso,
        private readonly ReservaServicio $reservas,
        private readonly EntrenamientoServicio $entrenamiento,
        private readonly AsignacionEntrenadorClienteServicio $asignaciones,
        private readonly ValoracionServicio $valoraciones,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $deportistaId = DB::table('clientes.deportistas')->where('usuario_id', $request->user()->id)->value('id');
        if (! $deportistaId) {
            return ApiResponse::exito('Portal personal consultado.', $this->vacio());
        }

        $id = (int) $deportistaId;
        $asistencias = $this->acceso->asistenciasDelCliente($id);
        $mes = now('America/Guayaquil')->format('Y-m');

        // Mi calendario: solo lo programado de hoy en adelante.
        $reservas = $this->reservas->reservasDelCliente($id, true)->map(fn (array $r): array => [
            'id' => $r['id'], 'fecha' => $r['fecha'], 'hora_inicio' => $r['hora_inicio'], 'hora_fin' => $r['hora_fin'],
            'estado' => $r['estado'], 'titulo' => $r['servicio_nombre'], 'sede' => $r['sede_nombre'], 'tipo' => 'RESERVA',
        ]);
        $sesiones = $this->entrenamiento->sesionesProgramadas($id)
            ->map(fn ($s): array => array_merge((array) $s, ['tipo' => 'ENTRENAMIENTO', 'hora_inicio' => null, 'hora_fin' => null, 'sede' => null]));

        $controles = $this->valoraciones->controlesCorporales($id);
        $primero = $controles->first();
        $ultimo = $controles->last();

        return ApiResponse::exito('Portal personal consultado.', [
            'asistencia' => [
                'total' => $asistencias->count(),
                'mes' => $asistencias->filter(fn ($a) => str_starts_with((string) $a->fecha_hora, $mes))->count(),
                'registros' => $asistencias,
            ],
            'calendario' => $reservas->concat($sesiones)->sortBy(fn ($i) => ($i['fecha'] ?? '').($i['hora_inicio'] ?? ''))->values(),
            'entrenador' => $this->asignaciones->entrenadorDelCliente($id),
            'resultados' => $this->entrenamiento->cumplimientoSesiones($id) + [
                'primer_control' => $primero,
                'ultimo_control' => $ultimo,
                'cambios' => $primero && $ultimo ? [
                    'peso_kg' => round((float) $ultimo->peso_kg - (float) $primero->peso_kg, 2),
                    'cintura_cm' => round((float) $ultimo->cintura_cm - (float) $primero->cintura_cm, 2),
                    'grasa_pct' => round((float) $ultimo->grasa_corporal_pct - (float) $primero->grasa_corporal_pct, 2),
                    'masa_magra_kg' => round((float) $ultimo->masa_magra_kg - (float) $primero->masa_magra_kg, 2),
                ] : null,
                'rm' => $this->entrenamiento->marcasActuales($id),
            ],
        ]);
    }

    private function vacio(): array
    {
        return ['asistencia' => ['total' => 0, 'mes' => 0, 'registros' => []], 'calendario' => [], 'entrenador' => null, 'resultados' => ['sesiones_completadas' => 0, 'sesiones_total' => 0, 'cumplimiento' => 0, 'primer_control' => null, 'ultimo_control' => null, 'cambios' => null, 'rm' => []]];
    }
}
