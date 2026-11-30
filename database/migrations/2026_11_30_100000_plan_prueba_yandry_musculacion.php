<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Plan de prueba autoguiado (sin entrenador) para el cliente con cédula
 * 1311718181, pedido para probar Mi rutina en la app: musculación y
 * entrenamiento deportivo, 4 semanas desde el 30/11/2026, lunes, miércoles y
 * viernes. Semanas 1-2 base; semanas 3-4 +5 % sobre RM y +2.5 kg en cargas fijas.
 * Si el plan ya existe o el cliente no está, no hace nada.
 */
return new class extends Migration
{
    private const CEDULA = '1311718181';
    private const NOMBRE = 'Musculación y entrenamiento deportivo';

    // ejercicio, bloque, series, repeticiones, tipo de carga, carga, descanso, notas
    private const DIAS = [
        'LUNES' => [
            ['Sentadilla', 'Fuerza', 4, '6', 'PORCENTAJE_RM', 70, 120, 'Bajar controlado hasta paralelo; subir fuerte.'],
            ['Peso muerto', 'Fuerza', 3, '5', 'PORCENTAJE_RM', 70, 150, 'Espalda neutra; la barra pegada a las piernas.'],
            ['Zancadas', 'Accesorios', 3, '10 por pierna', 'KG', 10, 60, 'Con mancuernas, peso por mano.'],
            ['Hip thrust', 'Accesorios', 3, '10', 'KG', 40, 90, 'Pausa de 1 s arriba.'],
            ['Plancha abdominal', 'Core', 3, '40 s', 'LIBRE', null, 45, 'Cuerpo en línea, sin hundir la cadera.'],
        ],
        'MIERCOLES' => [
            ['Press banca', 'Fuerza', 4, '6', 'PORCENTAJE_RM', 70, 120, 'Escápulas juntas; la barra al pecho medio.'],
            ['Remo con barra', 'Fuerza', 4, '8', 'KG', 40, 90, 'Torso a 45°, tirar hacia el ombligo.'],
            ['Press militar', 'Fuerza', 3, '8', 'PORCENTAJE_RM', 65, 90, 'De pie, glúteos y abdomen firmes.'],
            ['Dominadas', 'Accesorios', 3, '6', 'LIBRE', null, 90, 'Si no completas, usa banda de asistencia.'],
            ['Fondos', 'Accesorios', 3, '8', 'LIBRE', null, 75, 'Bajar hasta 90° de codo.'],
            ['Curl bíceps', 'Accesorios', 2, '12', 'KG', 10, 60, 'Con mancuernas, sin balancear.'],
        ],
        'VIERNES' => [
            ['Sentadilla', 'Potencia', 3, '5', 'PORCENTAJE_RM', 75, 150, 'Subir explosivo.'],
            ['Press banca', 'Potencia', 3, '5', 'PORCENTAJE_RM', 75, 150, 'Subir explosivo, bajar en 2 s.'],
            ['Peso muerto', 'Técnica', 3, '5', 'PORCENTAJE_RM', 60, 120, 'Trabajo de técnica, sin llegar al fallo.'],
            ['Burpees', 'Acondicionamiento', 4, '10', 'RPE', 8, 60, 'Ritmo alto y constante.'],
            ['Zancadas', 'Acondicionamiento', 3, '12 alternas', 'LIBRE', null, 60, 'Zancadas caminando, peso corporal.'],
            ['Plancha abdominal', 'Core', 3, '45 s', 'LIBRE', null, 45, 'Cuerpo en línea.'],
        ],
    ];

    // RM de partida estimados (peso x repeticiones, Epley). Se ajustan desde la web.
    private const RM = [
        ['Sentadilla', 80, 5],
        ['Press banca', 60, 6],
        ['Peso muerto', 100, 5],
        ['Press militar', 40, 6],
    ];

    public function up(): void
    {
        $clienteId = DB::table('clientes.deportistas as d')
            ->leftJoin('seguridad.users as u', 'u.id', '=', 'd.usuario_id')
            ->leftJoin('personas.personas as p', 'p.id', '=', 'd.persona_id')
            ->where(fn ($q) => $q->where('u.cedula', self::CEDULA)->orWhere('p.identificacion', self::CEDULA))
            ->value('d.id');
        if (! $clienteId || DB::table('entrenamiento.planes')->where('cliente_id', $clienteId)->where('nombre', self::NOMBRE)->exists()) {
            return;
        }

        $ejercicios = DB::table('entrenamiento.ejercicios')->pluck('id', 'nombre');
        $faltan = collect(self::DIAS)->flatten(1)->pluck(0)->merge(collect(self::RM)->pluck(0))->unique()->reject(fn ($n) => $ejercicios->has($n));
        if ($faltan->isNotEmpty()) {
            throw new RuntimeException('Faltan ejercicios para el plan de prueba: '.$faltan->implode(', '));
        }

        DB::transaction(function () use ($clienteId, $ejercicios): void {
            $ahora = now();
            foreach (self::RM as [$nombre, $peso, $reps]) {
                $existe = DB::table('entrenamiento.rm_registros')->where('cliente_id', $clienteId)->where('ejercicio_id', $ejercicios[$nombre])->exists();
                if (! $existe) {
                    DB::table('entrenamiento.rm_registros')->insert([
                        'cliente_id' => $clienteId, 'ejercicio_id' => $ejercicios[$nombre], 'tipo_registro' => 'ESTIMADO',
                        'peso' => $peso, 'repeticiones' => $reps, 'rm_estimado' => round($peso * (1 + $reps / 30), 2),
                        'fecha_registro' => '2026-11-30', 'observaciones' => 'RM de partida del plan de prueba (estimado).',
                        'created_at' => $ahora, 'updated_at' => $ahora,
                    ]);
                }
            }

            $planId = DB::table('entrenamiento.planes')->insertGetId([
                'cliente_id' => $clienteId, 'entrenador_id' => null, 'nombre' => self::NOMBRE,
                'objetivo' => 'Ganar fuerza en los básicos y mejorar la condición deportiva. 3 días por semana (lunes, miércoles, viernes). Semanas 1-2: base; semanas 3-4: +5 % de carga.',
                'fecha_inicio' => '2026-11-30', 'fecha_fin' => '2026-12-27', 'estado' => 'ACTIVO',
                'observaciones' => 'Plan autoguiado. Calentar 10 min antes (movilidad + 5 min de cardio suave). Si aparece dolor, detener la serie.',
                'created_at' => $ahora, 'updated_at' => $ahora,
            ]);

            foreach ([1, 2, 3, 4] as $semana) {
                foreach (self::DIAS as $dia => $lista) {
                    foreach ($lista as $i => [$nombre, $bloque, $series, $reps, $tipo, $carga, $descanso, $notas]) {
                        if ($semana >= 3 && $carga !== null) {
                            $carga += $tipo === 'PORCENTAJE_RM' ? 5 : ($tipo === 'KG' ? 2.5 : 0);
                        }
                        DB::table('entrenamiento.rutinas')->insert([
                            'plan_id' => $planId, 'ejercicio_id' => $ejercicios[$nombre], 'semana' => $semana, 'dia' => $dia,
                            'bloque' => $bloque, 'orden' => $i + 1, 'series' => $series, 'repeticiones' => $reps,
                            'carga_objetivo' => $carga, 'tipo_carga' => $tipo, 'descanso_segundos' => $descanso, 'notas' => $notas,
                            'created_at' => $ahora, 'updated_at' => $ahora,
                        ]);
                    }
                }
            }
        });
    }

    public function down(): void
    {
        // Datos de prueba: se finalizan desde la web si ya no se usan (no se eliminan).
    }
};
