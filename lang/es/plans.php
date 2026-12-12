<?php

declare(strict_types=1);

// Espacios y planos (docs/28 en la raíz).
return [
    'version_conflict' => ':name guardó este plano después de que lo abriera. Recárguelo para ver sus cambios.',
    'not_a_space' => 'Solo un espacio tiene plano.',
    'copy_of' => 'Copia de :name',
    'label_required' => 'Dé al elemento un nombre en al menos un idioma.',
    'generator' => [
        'too_small' => 'El área es demasiado pequeña para esta disposición.',
        'wrong_type' => 'Elija un tipo de elemento activo con asientos: una fila de asientos para filas, una mesa para un banquete.',
    ],
    'document' => [
        'not_object' => 'Debe ser un objeto.',
        'not_list' => 'Debe ser una lista.',
        'too_large' => 'El plano supera 1 MB.',
        'schema' => 'Versión de formato de plano desconocida.',
        'unit' => 'Los planos se miden en centímetros.',
        'bounds' => 'La sala necesita ancho y alto.',
        'too_many_elements' => 'Un plano tiene como máximo :max elementos.',
        'too_many_seats' => 'Un plano tiene como máximo :max asientos.',
        'too_many_element_seats' => 'Un elemento tiene como máximo :max asientos.',
        'too_many_icons' => 'Un plano tiene como máximo :max iconos.',
        'too_many_props' => 'Un elemento tiene como máximo 20 propiedades.',
        'seat_mode' => 'Los asientos deben ser uno de: :modes.',
        'seat_count' => 'El número de asientos debe ser un número entero de 1 a :max.',
        'key' => 'Use solo minúsculas, dígitos y guiones bajos.',
        'icon_path' => 'Un icono debe ser una ruta SVG de 4 KB como máximo.',
        'icon_missing' => 'Este icono no está en el plano.',
        'id' => 'Cada elemento necesita un id de letras, dígitos, "-" o "_".',
        'duplicate_id' => 'Este id está repetido.',
        'seat_id' => 'El id de un asiento es el id del elemento seguido de ".s" y un número (:element.s1).',
        'kind' => 'Forma desconocida.',
        'layer' => 'Este plano solo admite estas capas: :layers.',
        'colour' => 'Use un color hexadecimal, como #1F2937.',
        'scalar' => 'Debe ser texto, un número, sí/no o vacío.',
        'points' => 'Se necesitan al menos :min puntos.',
        'point' => 'Un punto es un par de números.',
        'leaves' => 'Una puerta tiene una o dos hojas.',
        'zone' => 'Solo un rectángulo, un círculo, una elipse o un polígono puede ser un área.',
        'text' => 'Debe ser texto.',
        'text_length' => 'Como máximo :max caracteres.',
        'plain_text' => 'Solo texto plano, sin caracteres de control.',
        'number' => 'Debe ser un número.',
        'range' => 'Debe estar entre :min y :max.',
    ],
];
