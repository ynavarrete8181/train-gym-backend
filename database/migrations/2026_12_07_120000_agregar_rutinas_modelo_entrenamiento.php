<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Rutinas modelo: un plan de entrenamiento sin cliente, armado por mes → semana → día,
 * para un tipo de membresía (Híbrido, Deportivo, Dirigido…) y un sexo (o ambos).
 * El cliente sin plan propio ve en la app el modelo de su membresía y su sexo;
 * el entrenador puede copiarlo a un plan propio del cliente y ajustarlo.
 *
 * Reutiliza entrenamiento.planes y entrenamiento.rutinas: el editor, la copia de
 * días y semanas y la app sirven igual para un plan de cliente y para un modelo.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE entrenamiento.planes ALTER COLUMN cliente_id DROP NOT NULL');
        DB::statement('ALTER TABLE entrenamiento.planes ADD COLUMN IF NOT EXISTS es_modelo boolean NOT NULL DEFAULT false');
        DB::statement('ALTER TABLE entrenamiento.planes ADD COLUMN IF NOT EXISTS membresia_plan_id bigint NULL REFERENCES membresias.planes(id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE entrenamiento.planes ADD COLUMN IF NOT EXISTS genero varchar(20) NULL');
        DB::statement('ALTER TABLE entrenamiento.planes ADD COLUMN IF NOT EXISTS modelo_origen_id bigint NULL REFERENCES entrenamiento.planes(id) ON DELETE SET NULL');
        DB::statement("ALTER TABLE entrenamiento.planes ADD CONSTRAINT planes_modelo_o_cliente CHECK ((es_modelo AND cliente_id IS NULL AND membresia_plan_id IS NOT NULL) OR (NOT es_modelo AND cliente_id IS NOT NULL))");
        DB::statement("ALTER TABLE entrenamiento.planes ADD CONSTRAINT planes_genero_valido CHECK (genero IS NULL OR genero IN ('FEMENINO', 'MASCULINO'))");
        DB::statement('CREATE INDEX IF NOT EXISTS planes_modelo_membresia_idx ON entrenamiento.planes (membresia_plan_id, genero) WHERE es_modelo');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS entrenamiento.planes_modelo_membresia_idx');
        DB::statement('ALTER TABLE entrenamiento.planes DROP CONSTRAINT IF EXISTS planes_genero_valido');
        DB::statement('ALTER TABLE entrenamiento.planes DROP CONSTRAINT IF EXISTS planes_modelo_o_cliente');
        // Los modelos no tienen cliente: se quitan antes de volver a exigirlo (sus rutinas caen en cascada si la FK lo permite).
        $modelos = DB::table('entrenamiento.planes')->where('es_modelo', true)->pluck('id');
        DB::table('entrenamiento.rutinas')->whereIn('plan_id', $modelos)->delete();
        DB::table('entrenamiento.planes')->whereIn('id', $modelos)->delete();
        DB::statement('ALTER TABLE entrenamiento.planes DROP COLUMN IF EXISTS modelo_origen_id');
        DB::statement('ALTER TABLE entrenamiento.planes DROP COLUMN IF EXISTS genero');
        DB::statement('ALTER TABLE entrenamiento.planes DROP COLUMN IF EXISTS membresia_plan_id');
        DB::statement('ALTER TABLE entrenamiento.planes DROP COLUMN IF EXISTS es_modelo');
        DB::statement('ALTER TABLE entrenamiento.planes ALTER COLUMN cliente_id SET NOT NULL');
    }
};
