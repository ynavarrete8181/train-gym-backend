<?php

return [
    /*
    | Subida de videos de ejercicios al servidor. Solo debe activarse donde el
    | backend tenga un disco permanente (volumen de Railway montado en
    | storage/app/public); sin él, los videos subidos se borran en cada despliegue.
    | Sin subida, el video se registra como enlace (YouTube «no listado»).
    */
    'subir_videos' => (bool) env('ENTRENAMIENTO_SUBIR_VIDEOS', false),

    // Sistemas de entrenamiento de Revive: los elige el entrenador en cada rutina.
    'sistemas' => ['Híbrido', 'Deportivo General', 'Musculación', 'Fortalecimiento'],

    // Listas fijas del catálogo de ejercicios: evitan grupos repetidos por tildes o plurales.
    'grupos_musculares' => ['Pecho', 'Espalda', 'Hombros', 'Brazos', 'Piernas', 'Glúteos', 'Abdomen', 'Cardio', 'Cuerpo completo'],
    'equipamientos' => ['Barra', 'Mancuernas', 'Máquina', 'Polea', 'Kettlebell', 'Banda elástica', 'Balón medicinal', 'Cajón', 'TRX', 'Peso corporal', 'Otro'],
    'tipos_entrenamiento' => ['Fuerza', 'Hipertrofia', 'Funcional', 'Core', 'HIIT', 'Cardio', 'Movilidad', 'Pliometría'],
];
