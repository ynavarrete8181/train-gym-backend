<?php

namespace App\Http\Controllers\Api\Agenda\Web;

use App\Http\Controllers\Controller;
use App\Services\Agenda\CatalogoServicioServicio;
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
 * Categorías y servicios (menú Servicios y Agenda).
 */
class CatalogoServicioControlador extends Controller
{
    use RespondeAgenda;

    public function __construct(
        private readonly CatalogoServicioServicio $catalogo,
    ) {
    }

    public function categorias(Request $request)
    {
        $resultado = $this->catalogo->listarCategorias($request->all());
        return $this->respuestaPaginada('Categorías consultadas.', $resultado, $this->metaFiltros());
    }

    public function guardarCategoria(Request $request, ?int $id = null)
    {
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'max:150', Rule::unique('pgsql.servicios.categorias_servicio', 'nombre')->ignore($id)],
            'descripcion' => 'nullable|string',
            'activo' => 'boolean',
        ]);

        return ApiResponse::exito('Categoría guardada correctamente.', (array) $this->catalogo->guardarCategoria($datos, $id), [], $id ? 200 : 201);
    }

    public function servicios(Request $request)
    {
        $resultado = $this->catalogo->listarServicios($request->all());
        return $this->respuestaPaginada('Servicios consultados.', $resultado, $this->metaFiltros());
    }

    public function guardarServicio(Request $request, ?int $id = null)
    {
        $datos = $request->validate([
            'categoria_id' => 'required|exists:pgsql.servicios.categorias_servicio,id',
            'nombre' => 'required|string|max:150',
            'descripcion' => 'nullable|string',
            'duracion_minutos' => 'required|integer|min:1|max:1440',
            'capacidad_base' => 'required|integer|min:1|max:500',
            'requiere_reserva' => 'boolean',
            'activo' => 'boolean',
        ]);

        return ApiResponse::exito('Servicio guardado correctamente.', (array) $this->catalogo->guardarServicio($datos, $id), [], $id ? 200 : 201);
    }
}
