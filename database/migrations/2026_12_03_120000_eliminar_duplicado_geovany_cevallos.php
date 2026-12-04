<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Geovanny Cevallos estaba dos veces: «Geovany Cevallos Cevallos», sin cédula ni datos,
 * pasado del sistema anterior el 19/10 (código 045), y «Geovanny Cevallos» con cédula
 * 1312893066, creado el 01/12 con su membresía MEMB-000045. Por pedido de la
 * administración se conserva el registro con cédula y se elimina el otro.
 *
 * El código anterior (045 → SCDVN) pasa al registro con cédula para no perder la
 * referencia. Resguardos: actúa solo si encuentra exactamente un registro de cada uno,
 * y si el registro sin cédula no tiene membresías, ventas, asistencias ni ningún otro
 * dato vinculado. Guarda una copia completa en auditoria.eventos.
 */
return new class extends Migration
{
    private const CEDULA = '1312893066';

    public function up(): void
    {
        $viejo = DB::table('clientes.deportistas as d')
            ->join('personas.personas as p', 'p.id', '=', 'd.persona_id')
            ->whereRaw("TRIM(p.nombres) ILIKE 'Geovany' AND TRIM(p.apellidos) ILIKE 'Cevallos Cevallos'")
            ->where(fn ($q) => $q->whereNull('p.identificacion')->orWhere('p.identificacion', ''))
            ->get(['d.id', 'd.persona_id', 'd.usuario_id']);
        $bueno = DB::table('clientes.deportistas as d')
            ->join('personas.personas as p', 'p.id', '=', 'd.persona_id')
            ->where('p.identificacion', self::CEDULA)
            ->get(['d.id', 'd.persona_id']);

        if ($viejo->count() !== 1 || $bueno->count() !== 1 || $viejo->first()->usuario_id) {
            Log::info('Duplicado Geovany: no se encontró exactamente un registro de cada uno; no se elimina nada.');
            return;
        }
        $depId = (int) $viejo->first()->id;
        $personaId = (int) $viejo->first()->persona_id;
        $buenoId = (int) $bueno->first()->id;

        // Cualquier tabla que mencione al registro viejo (salvo su ficha y sus códigos) detiene todo.
        $buscar = ['cliente_id' => $depId, 'deportista_id' => $depId, 'persona_id' => $personaId,
            'representante_persona_id' => $personaId, 'pagador_persona_id' => $personaId];
        $columnas = DB::select("select c.table_schema||'.'||c.table_name as t, c.column_name as c from information_schema.columns c
            join information_schema.tables tb on tb.table_schema=c.table_schema and tb.table_name=c.table_name and tb.table_type='BASE TABLE'
            where c.table_schema not in ('pg_catalog','information_schema','auditoria') and c.column_name in ('".implode("','", array_keys($buscar))."')");
        foreach ($columnas as $col) {
            if (in_array("{$col->t}.{$col->c}", ['clientes.deportistas.persona_id', 'clientes.deportista_codigos_historicos.deportista_id'], true)) {
                continue;
            }
            if (DB::table($col->t)->where($col->c, $buscar[$col->c])->exists()) {
                Log::warning("Duplicado Geovany: {$col->t}.{$col->c} todavía lo usa; no se elimina nada.");
                return;
            }
        }

        DB::transaction(function () use ($depId, $personaId, $buenoId): void {
            $copia = [
                'clientes.deportistas' => DB::table('clientes.deportistas')->where('id', $depId)->get()->all(),
                'personas.personas' => DB::table('personas.personas')->where('id', $personaId)->get()->all(),
                'clientes.deportista_codigos_historicos' => DB::table('clientes.deportista_codigos_historicos')->where('deportista_id', $depId)->get()->all(),
                'conservado' => ['deportista_id' => $buenoId, 'cedula' => self::CEDULA],
            ];

            DB::table('clientes.deportista_codigos_historicos')->where('deportista_id', $depId)
                ->update(['deportista_id' => $buenoId]);
            DB::table('clientes.deportistas')->where('id', $depId)->delete();
            DB::table('personas.personas')->where('id', $personaId)->delete();

            DB::table('auditoria.eventos')->insert([
                'usuario_nombre' => 'Sistema (migración)',
                'modulo' => 'clientes',
                'tabla' => 'clientes.deportistas',
                'registro_id' => (string) $depId,
                'accion' => 'ELIMINAR',
                'descripcion' => 'Duplicado eliminado por pedido de la administración: «Geovany Cevallos Cevallos» sin cédula ni datos vinculados. Se conserva «Geovanny Cevallos» (cédula ' . self::CEDULA . '), que recibe su código anterior. Copia completa en datos_antes.',
                'datos_antes' => json_encode($copia, JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);
        });

        Log::info('Duplicado Geovany: eliminado.', ['deportista' => $depId, 'conservado' => $buenoId]);
    }

    public function down(): void
    {
        // La copia completa queda en auditoria.eventos y en el respaldo previo.
    }
};
