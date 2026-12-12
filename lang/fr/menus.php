<?php

// Menus (root docs/30 §4): the catalogue, an event's selection, and the
// messages the portal and the panel show for them.
return [
    'errors' => [
        'menu_locked' => 'Le menu ne peut plus être modifié : il a été approuvé ou sa date limite est passée.',
        'menu_incomplete' => 'Le menu n\'est pas encore complet.',
        'version_conflict' => 'Quelqu\'un a modifié ce menu depuis que vous l\'avez ouvert. Rechargez-le pour voir la dernière version.',
    ],
    'validation' => [
        'not_offered' => 'Ce menu n\'est pas proposé pour cet événement.',
        'not_adult' => 'Choisissez ici un menu adulte, pas un menu enfant.',
        'not_children' => 'Choisissez ici un menu enfant.',
        'group_not_chosen' => 'Ce plat ne fait pas partie des menus choisis.',
        'option_not_in_group' => 'L\'une de ces options n\'est pas proposée pour ce plat.',
        'too_many' => 'Choisissez au plus une option.|Choisissez au plus :max options.',
        'too_few' => 'Choisissez au moins une option.|Choisissez au moins :min options.',
        'menu_required' => 'Choisissez un menu.',
        'chosen_not_offered' => 'Un menu déjà choisi pour cet événement ne peut pas être retiré de l\'offre. Modifiez d\'abord la sélection.',
        'not_a_guest_choice' => 'Pour ce plat, les invités ne choisissent pas d\'option.',
        'dish_not_picked' => 'Cette option ne fait pas partie de celles choisies pour ce plat.',
        'dishes_shape' => 'Envoyez chaque plat avec l\'option choisie, ou null.',
        'unknown_menu' => 'L\'un de ces menus n\'existe pas.',
        'not_part_of_menu' => 'Ce plat ou cette option appartient à un autre menu.',
        'unknown_language' => 'Le texte ne peut être rédigé que dans les langues prises en charge par le produit. Non prises en charge : :languages.',
        'name_required' => 'Indiquez un nom dans au moins une langue.',
        'too_many_photos' => 'Une option peut avoir au maximum :max photos.',
        'unknown_photo' => 'L\'une de ces photos n\'appartient pas à cette option.',
    ],
    'notifications' => [
        'submitted_title' => 'Menu envoyé pour approbation : :event',
        'submitted_message' => ':client a envoyé le menu de :event, le :date. Il attend votre approbation.',
    ],
];
