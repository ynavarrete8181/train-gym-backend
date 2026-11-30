<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 1 de reservas: cupo semanal por modalidad, cancelación tardía,
 * botón "Llegó" en recepción y "No asistió" automático.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agenda.reservas_dia', function (Blueprint $table): void {
            if (! Schema::hasColumn('agenda.reservas_dia', 'membresia_id')) {
                $table->unsignedBigInteger('membresia_id')->nullable()->index();
            }
            if (! Schema::hasColumn('agenda.reservas_dia', 'origen')) {
                $table->string('origen', 20)->nullable();
            }
            if (! Schema::hasColumn('agenda.reservas_dia', 'cancelacion_tardia')) {
                $table->boolean('cancelacion_tardia')->default(false);
            }
            if (! Schema::hasColumn('agenda.reservas_dia', 'cancelada_at')) {
                $table->timestamp('cancelada_at')->nullable();
            }
            if (! Schema::hasColumn('agenda.reservas_dia', 'asistio_at')) {
                $table->timestamp('asistio_at')->nullable();
            }
            if (! Schema::hasColumn('agenda.reservas_dia', 'asistencia_id')) {
                $table->unsignedBigInteger('asistencia_id')->nullable();
            }
            if (! Schema::hasColumn('agenda.reservas_dia', 'marcado_por')) {
                $table->unsignedBigInteger('marcado_por')->nullable();
            }
            if (! Schema::hasColumn('agenda.reservas_dia', 'motivo_excepcion')) {
                $table->text('motivo_excepcion')->nullable();
            }
        });

        if (! Schema::hasIndex('agenda.reservas_dia', 'reservas_dia_cliente_fecha_idx')) {
            Schema::table('agenda.reservas_dia', function (Blueprint $table): void {
                $table->index(['cliente_id', 'fecha'], 'reservas_dia_cliente_fecha_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::table('agenda.reservas_dia', function (Blueprint $table): void {
            $table->dropIndex('reservas_dia_cliente_fecha_idx');
            $table->dropColumn(['membresia_id', 'origen', 'cancelacion_tardia', 'cancelada_at', 'asistio_at', 'asistencia_id', 'marcado_por', 'motivo_excepcion']);
        });
    }
};
