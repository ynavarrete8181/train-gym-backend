<?php

namespace App\Services\Agenda;

use App\Services\Concerns\RegistraAuditoria;
use App\Services\Concerns\FiltraConsultas;
use Illuminate\Support\Facades\DB;

/**
 * Categorías y servicios del gimnasio (menú Servicios y Agenda).
 */
class CatalogoServicioServicio
{
    use RegistraAuditoria, FiltraConsultas;

    public function listarCategorias(array $filtros)
    {
        $query = DB::table('servicios.categorias_servicio');
        $this->buscar($query, $filtros['busqueda'] ?? null, ['nombre', 'descripcion']);
        $this->filtrarTexto($query, 'nombre', $filtros['nombre'] ?? null);
        $this->filtrarBooleano($query, 'activo', $filtros['estado'] ?? null);

        return $query->orderBy('nombre')->paginate($filtros['per_page'] ?? 5, ['*'], 'page', $filtros['page'] ?? 1);
    }

    public function guardarCategoria(array $datos, ?int $id = null): object
    {
        $antes = $id ? DB::table('servicios.categorias_servicio')->where('id', $id)->first() : null;
        $datos['updated_at'] = now();
        if ($id) {
            DB::table('servicios.categorias_servicio')->where('id', $id)->update($datos);
            $despues = DB::table('servicios.categorias_servicio')->where('id', $id)->first();
            $this->auditar('gimnasio', 'ACTUALIZAR', 'servicios.categorias_servicio', $id, $antes, $despues);
            return $despues;
        }

        $datos['created_at'] = now();
        $id = DB::table('servicios.categorias_servicio')->insertGetId($datos);
        $despues = DB::table('servicios.categorias_servicio')->where('id', $id)->first();
        $this->auditar('gimnasio', 'CREAR', 'servicios.categorias_servicio', $id, null, $despues);
        return $despues;
    }

    public function listarServicios(array $filtros)
    {
        $query = DB::table('servicios.servicios')
            ->leftJoin('servicios.categorias_servicio', 'servicios.servicios.categoria_id', '=', 'servicios.categorias_servicio.id')
            ->select(
                'servicios.servicios.*',
                'servicios.categorias_servicio.nombre as categoria_nombre'
            );

        $this->buscar($query, $filtros['busqueda'] ?? null, ['servicios.servicios.nombre', 'servicios.servicios.descripcion', 'servicios.categorias_servicio.nombre']);
        $this->filtrarTexto($query, 'servicios.servicios.nombre', $filtros['nombre'] ?? null);
        $this->filtrarTexto($query, 'servicios.categorias_servicio.nombre', $filtros['categoria'] ?? null);
        $this->filtrarBooleano($query, 'servicios.servicios.activo', $filtros['estado'] ?? null);

        return $query->orderBy('servicios.categorias_servicio.nombre')->orderBy('servicios.servicios.nombre')
            ->paginate($filtros['per_page'] ?? 5, ['*'], 'page', $filtros['page'] ?? 1);
    }

    public function guardarServicio(array $datos, ?int $id = null): object
    {
        $antes = $id ? DB::table('servicios.servicios')->where('id', $id)->first() : null;
        $datos['updated_at'] = now();
        if ($id) {
            DB::table('servicios.servicios')->where('id', $id)->update($datos);
            $despues = $this->obtenerServicio($id);
            $this->auditar('gimnasio', 'ACTUALIZAR', 'servicios.servicios', $id, $antes, $despues);
            return $despues;
        }

        $datos['created_at'] = now();
        $id = DB::table('servicios.servicios')->insertGetId($datos);
        $despues = $this->obtenerServicio($id);
        $this->auditar('gimnasio', 'CREAR', 'servicios.servicios', $id, null, $despues);
        return $despues;
    }

    public function opcionesFiltro(): array
    {
        return [
            'categorias' => DB::table('servicios.categorias_servicio')->where('activo', true)->orderBy('nombre')->get(),
            'servicios' => DB::table('servicios.servicios')->where('activo', true)->orderBy('nombre')->get(),
            'sedes' => DB::table('institucional.sedes')->where('activo', true)->orderBy('nombre')->get(['id_sede as id', 'nombre']),
        ];
    }

    private function obtenerServicio(int $id): object
    {
        return DB::table('servicios.servicios')
            ->leftJoin('servicios.categorias_servicio', 'servicios.servicios.categoria_id', '=', 'servicios.categorias_servicio.id')
            ->select('servicios.servicios.*', 'servicios.categorias_servicio.nombre as categoria_nombre')
            ->where('servicios.servicios.id', $id)
            ->first();
    }
}
