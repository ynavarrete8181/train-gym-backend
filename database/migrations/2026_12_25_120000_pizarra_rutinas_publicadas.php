<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Rutinas modelo que quien planifica tiene publicadas en la pizarra de cada sede (TV y app). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entrenamiento.pizarra_rutinas', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('sede_id');
            $table->foreignId('plan_id')->constrained('entrenamiento.planes')->cascadeOnDelete();
            $table->unsignedSmallInteger('orden');
            $table->unsignedBigInteger('publicado_por')->nullable();
            $table->timestamps();
            $table->foreign('sede_id')->references('id_sede')->on('institucional.sedes')->restrictOnDelete();
            $table->unique(['sede_id', 'plan_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('entrenamiento.pizarra_rutinas');
    }
};
