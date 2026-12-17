<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Catálogo de ejercicios: listas fijas de grupo muscular, equipamiento y tipo
 * (config/entrenamiento.php) y un catálogo base de ejercicios comunes de gimnasio
 * para que las rutinas modelo tengan de dónde elegir. Los videos se agregan
 * después desde Entrenamiento → Ejercicios (enlace de YouTube «no listado»).
 *
 * Los ejercicios que ya existen se conservan; solo se ajustan los valores que
 * no están en las listas («Libre» pasa a «Peso corporal»).
 */
return new class extends Migration
{
    private const REFERENCIAS = ['entrenamiento.rutinas', 'entrenamiento.rm_registros', 'entrenamiento.sesiones_ejercicios',
        'entrenamiento.rutina_transferencias', 'entrenamiento.pizarra_general_ejercicios'];

    public function up(): void
    {
        DB::table('entrenamiento.ejercicios')->where('equipamiento', 'Libre')->update(['equipamiento' => 'Peso corporal', 'updated_at' => now()]);
        DB::table('entrenamiento.ejercicios')->where('nombre', 'Hip thrust')->where('grupo_muscular', 'Piernas')->update(['grupo_muscular' => 'Glúteos', 'updated_at' => now()]);
        DB::statement("ALTER TABLE entrenamiento.ejercicios ALTER COLUMN equipamiento SET DEFAULT 'Peso corporal'");

        $ahora = now();
        $filas = array_map(fn (array $e): array => [
            'nombre' => $e[0], 'grupo_muscular' => $e[1], 'equipamiento' => $e[2], 'tipo_entrenamiento' => $e[3],
            'instrucciones' => $e[4], 'activo' => true, 'created_at' => $ahora, 'updated_at' => $ahora,
        ], self::ejercicios());
        // ON CONFLICT (nombre) DO NOTHING: no duplica ni pisa un ejercicio que ya exista con ese nombre.
        DB::table('entrenamiento.ejercicios')->insertOrIgnore($filas);
    }

    public function down(): void
    {
        $query = DB::table('entrenamiento.ejercicios as e')->whereIn('e.nombre', array_column(self::ejercicios(), 0));
        foreach (self::REFERENCIAS as $tabla) {
            $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from($tabla.' as r')->whereColumn('r.ejercicio_id', 'e.id'));
        }
        DB::table('entrenamiento.ejercicios')->whereIn('id', $query->pluck('e.id'))->delete();
        DB::statement("ALTER TABLE entrenamiento.ejercicios ALTER COLUMN equipamiento SET DEFAULT 'Libre'");
    }

    /** [nombre, grupo, equipamiento, tipo, instrucciones] */
    private static function ejercicios(): array
    {
        return [
            // Pecho
            ['Press banca con mancuernas', 'Pecho', 'Mancuernas', 'Hipertrofia', 'Acostado en banco plano, baja las mancuernas al nivel del pecho con codos a 45° y empuja hasta extender los brazos.'],
            ['Press inclinado con mancuernas', 'Pecho', 'Mancuernas', 'Hipertrofia', 'Banco a 30–45°. Baja controlado hasta la parte alta del pecho y empuja sin chocar las mancuernas.'],
            ['Press inclinado con barra', 'Pecho', 'Barra', 'Fuerza', 'Banco a 30–45°. Baja la barra a la parte alta del pecho y empuja manteniendo los omóplatos juntos.'],
            ['Aperturas con mancuernas', 'Pecho', 'Mancuernas', 'Hipertrofia', 'Codos ligeramente flexionados; abre los brazos en arco hasta sentir el estiramiento y vuelve juntando arriba.'],
            ['Cruce de poleas', 'Pecho', 'Polea', 'Hipertrofia', 'Poleas altas, un pie adelante; lleva las manos hacia abajo y al centro apretando el pecho.'],
            ['Press de pecho en máquina', 'Pecho', 'Máquina', 'Hipertrofia', 'Ajusta el asiento para que las manijas queden a la altura del pecho; empuja sin bloquear los codos.'],
            ['Pec deck', 'Pecho', 'Máquina', 'Hipertrofia', 'Espalda apoyada; junta los brazos al frente apretando el pecho y regresa controlado.'],
            ['Flexiones de pecho', 'Pecho', 'Peso corporal', 'Funcional', 'Manos a la altura de los hombros, cuerpo en línea recta; baja el pecho cerca del piso y empuja.'],
            // Espalda
            ['Jalón al pecho', 'Espalda', 'Polea', 'Hipertrofia', 'Agarre algo más ancho que los hombros; lleva la barra a la parte alta del pecho bajando los codos.'],
            ['Dominadas asistidas', 'Espalda', 'Máquina', 'Fuerza', 'Usa el contrapeso de la máquina; sube hasta pasar la barbilla sobre la barra y baja controlado.'],
            ['Remo con mancuerna a una mano', 'Espalda', 'Mancuernas', 'Hipertrofia', 'Rodilla y mano en el banco, espalda recta; lleva la mancuerna hacia la cadera.'],
            ['Remo sentado en polea', 'Espalda', 'Polea', 'Hipertrofia', 'Pecho alto; lleva el agarre al abdomen juntando los omóplatos, sin balancear el tronco.'],
            ['Remo en máquina', 'Espalda', 'Máquina', 'Hipertrofia', 'Pecho apoyado; tira de las manijas llevando los codos atrás y aprieta la espalda.'],
            ['Remo invertido en TRX', 'Espalda', 'TRX', 'Funcional', 'Cuerpo recto inclinado hacia atrás; tira del pecho hacia las manos y baja controlado.'],
            ['Pullover en polea', 'Espalda', 'Polea', 'Hipertrofia', 'Brazos casi extendidos; lleva la barra desde arriba hasta los muslos en arco.'],
            ['Hiperextensiones', 'Espalda', 'Peso corporal', 'Fuerza', 'En el banco romano, baja el tronco con la espalda recta y sube hasta alinear con las piernas.'],
            // Hombros
            ['Press de hombros con mancuernas', 'Hombros', 'Mancuernas', 'Hipertrofia', 'Sentado con espalda apoyada; empuja las mancuernas desde los hombros hasta arriba.'],
            ['Press Arnold', 'Hombros', 'Mancuernas', 'Hipertrofia', 'Empieza con palmas hacia ti y gira las muñecas mientras empujas hacia arriba.'],
            ['Elevaciones laterales', 'Hombros', 'Mancuernas', 'Hipertrofia', 'Codos ligeramente flexionados; eleva los brazos a los lados hasta la altura de los hombros.'],
            ['Elevaciones frontales', 'Hombros', 'Mancuernas', 'Hipertrofia', 'Eleva las mancuernas al frente hasta la altura de los hombros, sin balancear el cuerpo.'],
            ['Pájaros (deltoide posterior)', 'Hombros', 'Mancuernas', 'Hipertrofia', 'Tronco inclinado al frente; abre los brazos a los lados apretando la parte posterior del hombro.'],
            ['Face pull', 'Hombros', 'Polea', 'Hipertrofia', 'Cuerda a la altura de la cara; tira hacia la frente separando las manos y abriendo los codos.'],
            ['Remo al mentón', 'Hombros', 'Barra', 'Hipertrofia', 'Agarre al ancho de hombros; sube la barra pegada al cuerpo hasta el pecho con los codos arriba.'],
            ['Encogimientos de trapecio', 'Hombros', 'Mancuernas', 'Hipertrofia', 'Brazos extendidos; sube los hombros hacia las orejas, sostén un segundo y baja.'],
            // Brazos
            ['Curl con barra', 'Brazos', 'Barra', 'Hipertrofia', 'Codos pegados al cuerpo; sube la barra flexionando los codos sin balancear la espalda.'],
            ['Curl martillo', 'Brazos', 'Mancuernas', 'Hipertrofia', 'Palmas mirándose entre sí; sube las mancuernas sin mover los codos.'],
            ['Curl en polea', 'Brazos', 'Polea', 'Hipertrofia', 'Polea baja; flexiona los codos manteniéndolos fijos a los costados.'],
            ['Curl concentrado', 'Brazos', 'Mancuernas', 'Hipertrofia', 'Sentado, codo apoyado en el muslo; sube la mancuerna lento y aprieta arriba.'],
            ['Extensión de tríceps en polea', 'Brazos', 'Polea', 'Hipertrofia', 'Codos pegados al cuerpo; extiende los brazos hacia abajo y regresa sin mover los codos.'],
            ['Extensión de tríceps sobre la cabeza', 'Brazos', 'Mancuernas', 'Hipertrofia', 'Mancuerna detrás de la cabeza con ambas manos; extiende los codos hacia arriba.'],
            ['Press francés', 'Brazos', 'Barra', 'Hipertrofia', 'Acostado; baja la barra hacia la frente flexionando solo los codos y extiende.'],
            ['Patada de tríceps', 'Brazos', 'Mancuernas', 'Hipertrofia', 'Tronco inclinado, codo alto y fijo; extiende el brazo hacia atrás.'],
            ['Fondos en banco', 'Brazos', 'Peso corporal', 'Funcional', 'Manos en el borde del banco; baja flexionando los codos hacia atrás y empuja.'],
            // Piernas
            ['Sentadilla goblet', 'Piernas', 'Kettlebell', 'Funcional', 'Sostén la pesa al pecho; baja con la espalda recta y rodillas en dirección de la punta de los pies.'],
            ['Sentadilla frontal', 'Piernas', 'Barra', 'Fuerza', 'Barra sobre los hombros al frente, codos altos; baja manteniendo el tronco erguido.'],
            ['Sentadilla búlgara', 'Piernas', 'Mancuernas', 'Fuerza', 'Pie trasero sobre un banco; baja la rodilla de atrás hacia el piso y empuja con la pierna de adelante.'],
            ['Sentadilla sumo con mancuerna', 'Piernas', 'Mancuernas', 'Fuerza', 'Pies más anchos que la cadera y puntas afuera; baja sosteniendo la mancuerna entre las piernas.'],
            ['Sentadilla hack', 'Piernas', 'Máquina', 'Hipertrofia', 'Espalda apoyada en la máquina; baja hasta 90° o más y empuja con todo el pie.'],
            ['Prensa de piernas', 'Piernas', 'Máquina', 'Hipertrofia', 'Pies al ancho de hombros; baja la plataforma sin despegar la cadera y empuja sin bloquear rodillas.'],
            ['Extensión de cuádriceps', 'Piernas', 'Máquina', 'Hipertrofia', 'Extiende las rodillas hasta arriba, sostén un segundo y baja controlado.'],
            ['Curl femoral acostado', 'Piernas', 'Máquina', 'Hipertrofia', 'Boca abajo; flexiona las rodillas llevando los talones hacia los glúteos.'],
            ['Curl femoral sentado', 'Piernas', 'Máquina', 'Hipertrofia', 'Muslos fijos; flexiona las rodillas hacia abajo y regresa lento.'],
            ['Peso muerto rumano', 'Piernas', 'Barra', 'Fuerza', 'Rodillas apenas flexionadas; baja la barra pegada a las piernas llevando la cadera atrás.'],
            ['Subidas al cajón', 'Piernas', 'Cajón', 'Funcional', 'Sube al cajón empujando con la pierna de arriba y baja controlado; alterna o completa un lado.'],
            ['Elevación de talones de pie', 'Piernas', 'Máquina', 'Hipertrofia', 'Sube en puntas de pie lo más alto posible y baja estirando la pantorrilla.'],
            ['Elevación de talones sentado', 'Piernas', 'Máquina', 'Hipertrofia', 'Rodillas a 90°; eleva los talones y baja lento.'],
            // Glúteos
            ['Puente de glúteos', 'Glúteos', 'Peso corporal', 'Hipertrofia', 'Acostado boca arriba con rodillas flexionadas; eleva la cadera apretando los glúteos.'],
            ['Patada de glúteo en polea', 'Glúteos', 'Polea', 'Hipertrofia', 'Tobillera en la polea baja; lleva la pierna atrás sin arquear la espalda.'],
            ['Patada de glúteo en cuadrupedia', 'Glúteos', 'Peso corporal', 'Hipertrofia', 'En cuatro apoyos; eleva una pierna flexionada hacia el techo apretando el glúteo.'],
            ['Abducción de cadera en máquina', 'Glúteos', 'Máquina', 'Hipertrofia', 'Sentado; abre las piernas contra la resistencia y regresa controlado.'],
            ['Abducción con banda', 'Glúteos', 'Banda elástica', 'Funcional', 'Banda sobre las rodillas; en semisentadilla da pasos laterales o abre las rodillas.'],
            ['Peso muerto sumo', 'Glúteos', 'Barra', 'Fuerza', 'Pies anchos y agarre por dentro de las piernas; sube extendiendo cadera y rodillas a la vez.'],
            // Abdomen
            ['Crunch abdominal', 'Abdomen', 'Peso corporal', 'Core', 'Boca arriba con rodillas flexionadas; despega los hombros del piso contrayendo el abdomen.'],
            ['Crunch en polea', 'Abdomen', 'Polea', 'Core', 'De rodillas frente a la polea alta; flexiona el tronco llevando los codos a los muslos.'],
            ['Plancha lateral', 'Abdomen', 'Peso corporal', 'Core', 'Apoyado en el antebrazo de lado; mantén el cuerpo recto sin dejar caer la cadera.'],
            ['Elevación de piernas colgado', 'Abdomen', 'Peso corporal', 'Core', 'Colgado de la barra; sube las piernas sin balancearte y baja lento.'],
            ['Rueda abdominal', 'Abdomen', 'Otro', 'Core', 'De rodillas; rueda hacia adelante con el abdomen apretado y regresa sin arquear la espalda.'],
            ['Russian twist', 'Abdomen', 'Balón medicinal', 'Core', 'Sentado con el tronco inclinado atrás; gira llevando el balón de un lado al otro.'],
            ['Dead bug', 'Abdomen', 'Peso corporal', 'Core', 'Boca arriba, brazos y rodillas arriba; extiende brazo y pierna contrarios sin despegar la zona lumbar.'],
            ['Pallof press', 'Abdomen', 'Polea', 'Core', 'De lado a la polea; empuja el agarre al frente y resiste la rotación del tronco.'],
            // Cardio
            ['Mountain climbers', 'Cardio', 'Peso corporal', 'HIIT', 'En posición de plancha; lleva las rodillas al pecho de forma alternada y rápida.'],
            ['Jumping jacks', 'Cardio', 'Peso corporal', 'Cardio', 'Salta abriendo piernas y brazos a la vez y vuelve a cerrar.'],
            ['Skipping (rodillas arriba)', 'Cardio', 'Peso corporal', 'HIIT', 'Trota en el sitio subiendo las rodillas a la altura de la cadera.'],
            ['Saltos de cuerda', 'Cardio', 'Otro', 'Cardio', 'Salta con los pies juntos girando la cuerda con las muñecas.'],
            ['Cuerdas de batalla', 'Cardio', 'Otro', 'HIIT', 'En semisentadilla; genera ondas con las cuerdas alternando o con ambos brazos.'],
            ['Remo ergómetro', 'Cardio', 'Máquina', 'Cardio', 'Empuja primero con las piernas, luego inclina el tronco y tira con los brazos.'],
            ['Bicicleta estática', 'Cardio', 'Máquina', 'Cardio', 'Ajusta el asiento a la altura de la cadera; pedalea a la intensidad indicada.'],
            ['Caminadora', 'Cardio', 'Máquina', 'Cardio', 'Camina o trota a la velocidad e inclinación indicadas sin sujetarte de las barras.'],
            ['Elíptica', 'Cardio', 'Máquina', 'Cardio', 'Movimiento continuo de brazos y piernas a la resistencia indicada.'],
            // Cuerpo completo y pliometría
            ['Swing con kettlebell', 'Cuerpo completo', 'Kettlebell', 'Funcional', 'Lleva la pesa entre las piernas con la cadera atrás y proyéctala al frente extendiendo la cadera.'],
            ['Thruster', 'Cuerpo completo', 'Mancuernas', 'Funcional', 'Sentadilla con las mancuernas en los hombros y al subir empújalas sobre la cabeza.'],
            ['Wall ball', 'Cuerpo completo', 'Balón medicinal', 'Funcional', 'Sentadilla con el balón al pecho y al subir lánzalo a un punto alto de la pared.'],
            ['Paseo del granjero', 'Cuerpo completo', 'Mancuernas', 'Funcional', 'Camina erguido con una pesa pesada en cada mano, abdomen firme.'],
            ['Turkish get-up', 'Cuerpo completo', 'Kettlebell', 'Funcional', 'Desde acostado, levántate paso a paso con la pesa extendida sobre la cabeza.'],
            ['Cargada de potencia', 'Cuerpo completo', 'Barra', 'Fuerza', 'Desde el piso, extiende cadera explosivamente y recibe la barra sobre los hombros.'],
            ['Lanzamiento de balón medicinal', 'Cuerpo completo', 'Balón medicinal', 'Pliometría', 'Lanza el balón con fuerza contra el piso o la pared usando todo el cuerpo.'],
            ['Saltos al cajón', 'Piernas', 'Cajón', 'Pliometría', 'Salta con ambos pies al cajón cayendo suave en semisentadilla; baja caminando.'],
            ['Sentadilla con salto', 'Piernas', 'Peso corporal', 'Pliometría', 'Baja en sentadilla y salta explosivo; cae suave y repite.'],
            // Movilidad
            ['Movilidad de cadera 90/90', 'Piernas', 'Peso corporal', 'Movilidad', 'Sentado con ambas piernas a 90°; gira las rodillas de un lado al otro manteniendo el tronco erguido.'],
            ['Estiramiento de isquiotibiales', 'Piernas', 'Peso corporal', 'Movilidad', 'Pierna extendida; inclina el tronco desde la cadera con la espalda recta y sostén.'],
            ['Rotaciones torácicas', 'Espalda', 'Peso corporal', 'Movilidad', 'De lado con rodillas flexionadas; abre el brazo de arriba girando el pecho hacia el techo.'],
            ['Gato-camello', 'Espalda', 'Peso corporal', 'Movilidad', 'En cuatro apoyos; alterna redondear y arquear la espalda lentamente.'],
            ['Movilidad de hombros con banda', 'Hombros', 'Banda elástica', 'Movilidad', 'Sostén la banda con agarre ancho y pásala por encima de la cabeza hacia atrás y adelante.'],
        ];
    }
};
