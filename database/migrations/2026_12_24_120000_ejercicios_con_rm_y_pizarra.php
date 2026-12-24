<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Marca «mide_rm»: a qué ejercicios se les toma la prueba de RM (lo decide el
 * entrenador desde el catálogo). Inician los cuatro que usa Revive: sentadilla,
 * peso muerto, cargada de potencia y press plano (Press banca).
 *
 * Agrega además los ejercicios de la pizarra de Híbrido y Deportivo General
 * que no estaban en el catálogo. Los que ya existen se conservan.
 */
return new class extends Migration
{
    private const CON_RM = ['Sentadilla', 'Peso muerto', 'Cargada de potencia', 'Press banca'];

    private const REFERENCIAS = ['entrenamiento.rutinas', 'entrenamiento.rm_registros', 'entrenamiento.sesiones_ejercicios',
        'entrenamiento.rutina_transferencias', 'entrenamiento.pizarra_general_ejercicios'];

    public function up(): void
    {
        DB::statement('ALTER TABLE entrenamiento.ejercicios ADD COLUMN IF NOT EXISTS mide_rm boolean NOT NULL DEFAULT false');
        DB::table('entrenamiento.ejercicios')->whereIn('nombre', self::CON_RM)->update(['mide_rm' => true, 'updated_at' => now()]);

        $ahora = now();
        DB::table('entrenamiento.ejercicios')->insertOrIgnore(array_map(fn (array $e): array => [
            'nombre' => $e[0], 'grupo_muscular' => $e[1], 'equipamiento' => $e[2], 'tipo_entrenamiento' => $e[3],
            'instrucciones' => $e[4], 'activo' => true, 'created_at' => $ahora, 'updated_at' => $ahora,
        ], self::ejercicios()));
    }

    public function down(): void
    {
        $query = DB::table('entrenamiento.ejercicios as e')->whereIn('e.nombre', array_column(self::ejercicios(), 0));
        foreach (self::REFERENCIAS as $tabla) {
            $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from($tabla.' as r')->whereColumn('r.ejercicio_id', 'e.id'));
        }
        DB::table('entrenamiento.ejercicios')->whereIn('id', $query->pluck('e.id'))->delete();
        DB::statement('ALTER TABLE entrenamiento.ejercicios DROP COLUMN IF EXISTS mide_rm');
    }

    /** [nombre, grupo, equipamiento, tipo, instrucciones] */
    private static function ejercicios(): array
    {
        return [
            // Híbrido hombres
            ['Caminata de puntillas', 'Piernas', 'Peso corporal', 'Funcional', 'Camina con los talones elevados, pasos cortos y el abdomen firme, de ida y vuelta.'],
            ['Elevación de talón a un pie sobre disco', 'Piernas', 'Otro', 'Hipertrofia', 'Apoya la punta de un pie sobre el disco, baja el talón con control y sube al máximo. Completa un lado y cambia.'],
            ['Lanzamiento lateral de balón al piso', 'Abdomen', 'Balón medicinal', 'Core', 'Lleva el balón arriba y lánzalo con fuerza al piso a un costado, girando el tronco y la cadera. Completa un lado y cambia.'],
            ['Pogos con mancuernas', 'Piernas', 'Mancuernas', 'Pliometría', 'Con una mancuerna en cada mano, da saltos cortos y rápidos usando los tobillos, con las rodillas casi extendidas.'],
            ['Hiperextensión en GHD con disco', 'Espalda', 'Máquina', 'Fuerza', 'En el banco GHD, sujeta el disco al pecho, baja el tronco con la espalda neutra y sube hasta quedar alineado.'],
            ['Curl predicador', 'Brazos', 'Barra', 'Hipertrofia', 'Apoya los brazos en el banco predicador, sube la barra sin despegar los codos y baja lento.'],
            ['Trote de puntillas', 'Cardio', 'Peso corporal', 'Cardio', 'Trota suave apoyando solo la parte delantera del pie, con pasos cortos y postura erguida.'],
            // Híbrido mujeres
            ['Zancada en reverencia', 'Glúteos', 'Peso corporal', 'Funcional', 'Lleva una pierna atrás y en diagonal, cruzando por detrás de la otra. Baja con control y vuelve al centro.'],
            ['Trineo a una pierna', 'Piernas', 'Otro', 'Funcional', 'Desplaza el trineo impulsando con una sola pierna, con el tronco firme, de ida y vuelta. Cambia de pierna.'],
            ['Peso muerto unilateral en trampolín', 'Glúteos', 'Otro', 'Funcional', 'De pie sobre una pierna en el minitrampolín, inclina el tronco con la espalda neutra y vuelve apretando el glúteo.'],
            // Deportivo general
            ['Drop jump', 'Piernas', 'Cajón', 'Pliometría', 'Déjate caer del cajón y, al tocar el piso, salta lo más alto y rápido posible. Aumenta la altura de forma gradual.'],
            ['Pogos a una pierna con mancuerna', 'Piernas', 'Mancuernas', 'Pliometría', 'Con una mancuerna en la mano, da saltos cortos y rápidos sobre un solo pie usando el tobillo. Cambia de pierna.'],
            ['Salto desde sentado', 'Piernas', 'Cajón', 'Pliometría', 'Sentado en el cajón y sin impulso previo, salta verticalmente lo más alto posible y cae suave.'],
            ['Salto desde arrodillado', 'Piernas', 'Peso corporal', 'Pliometría', 'De rodillas, impulsa la cadera y los brazos para saltar y caer en posición de media sentadilla.'],
            ['Sentadilla búlgara con salto', 'Piernas', 'Peso corporal', 'Pliometría', 'Con el pie de atrás elevado, baja con control y salta con la pierna de adelante. Cae suave y cambia de lado.'],
        ];
    }
};
