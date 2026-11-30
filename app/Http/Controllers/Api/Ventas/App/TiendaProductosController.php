<?php

namespace App\Http\Controllers\Api\Ventas\App;

use App\Http\Controllers\Controller;
use App\Services\Ventas\VentaPosServicio;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class TiendaProductosController extends Controller
{
    public function __invoke(Request $request, VentaPosServicio $pos): JsonResponse
    {
        $datos = $request->validate([
            'sede_id' => ['nullable', 'integer', 'exists:pgsql.institucional.sedes,id_sede'],
        ]);

        $sedeId = isset($datos['sede_id']) ? (int) $datos['sede_id'] : null;

        $columnas = ['p.id', 'p.codigo', 'p.nombre', 'p.descripcion', 'p.marca', 'p.imagen_url', 'p.imagen_path', 'p.controla_stock'];

        // Misma regla que el POS: solo lo que recepción puede cobrar en la sede.
        $query = $sedeId
            ? $pos->productosVendibles($sedeId)->select($columnas)
                ->addSelect('ps.precio as precio_venta')
                ->selectRaw('COALESCE(ss.stock_actual, 0) as stock_actual')
            : DB::table('inventario.productos as p')->where('p.activo', true)
                ->whereExists(fn ($q) => $q->from('inventario.producto_precios_sede as ps')
                    ->whereColumn('ps.producto_id', 'p.id')->where('ps.activo', true))
                ->select($columnas)->addSelect('p.precio_venta', 'p.stock_actual');

        $productos = $query
            ->orderByRaw("CASE WHEN COALESCE(NULLIF(p.imagen_url, ''), NULLIF(p.imagen_path, '')) IS NULL THEN 1 ELSE 0 END")
            ->orderBy('p.nombre')
            ->limit(30)
            ->get()
            ->map(function ($producto): array {
                $imagen = $producto->imagen_url;
                if (! $imagen && $producto->imagen_path) {
                    $imagen = url(Storage::url($producto->imagen_path));
                }

                return [
                    'id' => $producto->id,
                    'nombre' => $producto->nombre,
                    'descripcion' => $producto->descripcion,
                    'marca' => $producto->marca,
                    'imagen_url' => $imagen,
                    'precio_venta' => (float) $producto->precio_venta,
                    'stock_actual' => (float) $producto->stock_actual,
                    'disponible' => ! $producto->controla_stock || (float) $producto->stock_actual > 0,
                ];
            })
            ->values()
            ->all();

        return ApiResponse::exito('Catálogo de productos disponible.', $productos);
    }
}
