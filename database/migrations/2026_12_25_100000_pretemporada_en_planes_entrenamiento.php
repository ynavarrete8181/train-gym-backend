<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Pretemporada: plan propio con fechas que manda sobre los demás mientras dura. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE entrenamiento.planes ADD COLUMN IF NOT EXISTS es_pretemporada boolean NOT NULL DEFAULT false');
        DB::statement('ALTER TABLE entrenamiento.planes ADD CONSTRAINT planes_pretemporada_con_fechas
            CHECK (NOT es_pretemporada OR (NOT es_modelo AND fecha_fin IS NOT NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE entrenamiento.planes DROP CONSTRAINT IF EXISTS planes_pretemporada_con_fechas');
        DB::statement('ALTER TABLE entrenamiento.planes DROP COLUMN IF EXISTS es_pretemporada');
    }
};
