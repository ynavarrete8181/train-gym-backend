<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Una rutina modelo puede no ser de ninguna membresía: se arma solo para publicarla en la pizarra. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE entrenamiento.planes DROP CONSTRAINT IF EXISTS planes_modelo_o_cliente');
        DB::statement('ALTER TABLE entrenamiento.planes ADD CONSTRAINT planes_modelo_o_cliente
            CHECK ((es_modelo AND cliente_id IS NULL) OR (NOT es_modelo AND cliente_id IS NOT NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE entrenamiento.planes DROP CONSTRAINT IF EXISTS planes_modelo_o_cliente');
        // NOT VALID: conserva las que ya existan sin membresía y solo exige la regla a las nuevas.
        DB::statement('ALTER TABLE entrenamiento.planes ADD CONSTRAINT planes_modelo_o_cliente
            CHECK ((es_modelo AND cliente_id IS NULL AND membresia_plan_id IS NOT NULL) OR (NOT es_modelo AND cliente_id IS NOT NULL)) NOT VALID');
    }
};
