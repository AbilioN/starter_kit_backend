<?php

// Menus (root docs/30 §4): the catalogue, an event's selection, and the
// messages the portal and the panel show for them.
return [
    'errors' => [
        'menu_locked' => 'The menu can no longer be changed: it was approved or its deadline has passed.',
        'menu_incomplete' => 'The menu is not complete yet.',
        'version_conflict' => 'Someone changed this menu since you opened it. Reload it to see the latest version.',
    ],
    'validation' => [
        'not_offered' => 'This menu is not offered for this event.',
        'not_adult' => 'Choose an adult menu here, not a children\'s menu.',
        'not_children' => 'Choose a children\'s menu here.',
        'group_not_chosen' => 'This course is not part of the chosen menus.',
        'option_not_in_group' => 'One of these dishes is not offered in this course.',
        'too_many' => 'Choose at most one option.|Choose at most :max options.',
        'too_few' => 'Choose at least one option.|Choose at least :min options.',
        'menu_required' => 'Choose a menu.',
        'chosen_not_offered' => 'A menu already chosen for this event cannot be taken out of the offer. Change the selection first.',
        'not_a_guest_choice' => 'In this course the guests do not choose a dish.',
        'dish_not_picked' => 'This dish is not one of the dishes chosen for this course.',
        'dishes_shape' => 'Send each course with the dish chosen for it, or null.',
        'unknown_menu' => 'One of these menus does not exist.',
        'not_part_of_menu' => 'This course or dish belongs to another menu.',
        'unknown_language' => 'Text can only be written in the languages this product supports. Not supported: :languages.',
        'name_required' => 'Give it a name in at least one language.',
        'too_many_photos' => 'A dish can have at most :max photos.',
        'unknown_photo' => 'One of these photos does not belong to this dish.',
    ],
    'notifications' => [
        'submitted_title' => 'Menu sent for approval: :event',
        'submitted_message' => ':client sent the menu for :event on :date. It is waiting for your approval.',
    ],
];
