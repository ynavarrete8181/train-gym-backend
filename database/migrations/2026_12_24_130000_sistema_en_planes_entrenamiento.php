<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sistema de entrenamiento de cada rutina (lista en config/entrenamiento.php).
 * Es un dato propio del plan: la membresía solo lo sugiere y el entrenador decide.
 * A los planes que ya existen se les pone solo cuando su membresía lo dice claro.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE entrenamiento.planes ADD COLUMN IF NOT EXISTS sistema varchar(40)');
        DB::statement("UPDATE entrenamiento.planes p SET sistema = CASE
                WHEN mp.nombre ILIKE '%híbrido%' OR mp.nombre ILIKE '%hibrido%' THEN 'Híbrido'
                WHEN mp.nombre ILIKE '%deportivo%' THEN 'Deportivo General'
                WHEN mp.nombre ILIKE '%musculaci%' THEN 'Musculación' END
            FROM membresias.planes mp WHERE mp.id = p.membresia_plan_id AND p.sistema IS NULL");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE entrenamiento.planes DROP COLUMN IF EXISTS sistema');
    }
};
