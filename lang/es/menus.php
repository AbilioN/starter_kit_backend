<?php

// Menus (root docs/30 §4): the catalogue, an event's selection, and the
// messages the portal and the panel show for them.
return [
    'errors' => [
        'menu_locked' => 'El menú ya no se puede cambiar: fue aprobado o su plazo ha terminado.',
        'menu_incomplete' => 'El menú aún no está completo.',
        'version_conflict' => 'Alguien cambió este menú después de que lo abriera. Vuelva a cargarlo para ver la última versión.',
    ],
    'validation' => [
        'not_offered' => 'Este menú no se ofrece para este evento.',
        'not_adult' => 'Elija aquí un menú de adultos, no un menú infantil.',
        'not_children' => 'Elija aquí un menú infantil.',
        'group_not_chosen' => 'Este plato no forma parte de los menús elegidos.',
        'option_not_in_group' => 'Una de estas opciones no se ofrece en este plato.',
        'too_many' => 'Elija como máximo una opción.|Elija como máximo :max opciones.',
        'too_few' => 'Elija al menos una opción.|Elija al menos :min opciones.',
        'menu_required' => 'Elija un menú.',
        'chosen_not_offered' => 'Un menú ya elegido para este evento no se puede retirar de la oferta. Cambie primero la selección.',
        'not_a_guest_choice' => 'En este plato los invitados no eligen una opción.',
        'dish_not_picked' => 'Esta opción no es una de las elegidas para este plato.',
        'dishes_shape' => 'Envíe cada plato con la opción elegida, o null.',
        'unknown_menu' => 'Uno de estos menús no existe.',
        'not_part_of_menu' => 'Este plato u opción pertenece a otro menú.',
        'unknown_language' => 'El texto solo puede escribirse en los idiomas que admite el producto. No admitidos: :languages.',
        'name_required' => 'Indica un nombre en al menos un idioma.',
        'too_many_photos' => 'Una opción puede tener como máximo :max fotos.',
        'unknown_photo' => 'Una de estas fotos no pertenece a esta opción.',
    ],
    'notifications' => [
        'submitted_title' => 'Menú enviado para aprobación: :event',
        'submitted_message' => ':client envió el menú de :event, el :date. Espera su aprobación.',
    ],
];
