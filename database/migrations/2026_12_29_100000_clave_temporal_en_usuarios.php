<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Clave temporal: la genera un administrador, vence y obliga a crear una propia al entrar. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('seguridad.users', function (Blueprint $table): void {
            $table->boolean('requiere_cambio_password')->default(false);
            $table->timestamp('clave_temporal_expira_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('seguridad.users', function (Blueprint $table): void {
            $table->dropColumn(['requiere_cambio_password', 'clave_temporal_expira_at']);
        });
    }
};
