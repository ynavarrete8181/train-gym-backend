<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Marca en el plan si se puede cobrar a consumidor final, sin asignarlo a un deportista.
 * Solo aplica a pases diarios sin entrenador; se activa en los que ya se vendían así.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('membresias.planes', 'permite_consumidor_final')) {
            Schema::table('membresias.planes', function (Blueprint $table): void {
                $table->boolean('permite_consumidor_final')->default(false);
            });
        }

        DB::table('membresias.planes')
            ->where('tipo_producto', 'PASE_DIARIO')
            ->where('requiere_entrenador', false)
            ->update(['permite_consumidor_final' => true]);

        $this->refrescarVistaPlanes();
    }

    public function down(): void
    {
        if (Schema::hasColumn('membresias.planes', 'permite_consumidor_final')) {
            DB::statement('DROP VIEW IF EXISTS gimnasio.planes');
            Schema::table('membresias.planes', function (Blueprint $table): void {
                $table->dropColumn('permite_consumidor_final');
            });
            $this->refrescarVistaPlanes();
        }
    }

    private function refrescarVistaPlanes(): void
    {
        DB::statement('DROP VIEW IF EXISTS gimnasio.planes');
        DB::statement('CREATE VIEW gimnasio.planes AS SELECT * FROM membresias.planes');
    }
};
