<?php

declare(strict_types=1);

// Contacts, deals and pipelines (CrmConflictException and friends).
return [
    'last_active_stage' => 'C\'est la dernière étape active de ce pipeline. Ajoutez-en une autre avant de la désactiver.',
    'last_active_pipeline' => 'C\'est le dernier pipeline actif. Ajoutez-en un autre avant de le désactiver.',
    'default_pipeline_retire' => 'C\'est le pipeline par défaut. Choisissez-en un autre par défaut avant de le désactiver.',
    'default_pipeline_unset' => 'Il y a toujours un pipeline par défaut. Choisissez-en plutôt un autre par défaut.',
    'stage_has_deals' => 'Une affaire se trouve encore à cette étape. Choisissez l\'étape où la déplacer.|:count affaires se trouvent encore à cette étape. Choisissez l\'étape où les déplacer.',
    'move_target_invalid' => 'Choisissez une autre étape, active, où déplacer les affaires.',
    'inactive_stage' => 'Cette étape est désactivée. Choisissez une étape active.',
    'stage_order_mismatch' => 'L\'ordre doit inclure chaque étape de ce pipeline exactement une fois.',
    'contact_has_deals' => 'Ce contact a une affaire. Supprimez-la d\'abord.|Ce contact a :count affaires. Supprimez-les d\'abord.',
    'contact_is_client' => 'Ce contact est un client ayant accès au portail et ne peut pas être supprimé.',
    'activity_not_author' => 'Seule la personne qui a enregistré cette entrée peut la modifier ou la supprimer.',
    'message_immutable' => 'Un message fait partie de la conversation avec le client et ne peut être ni modifié ni supprimé.',
    'contact_not_readable' => 'Ce contact est attribué à quelqu\'un d\'autre.',
    'deal_not_readable' => 'Cette affaire est attribuée à quelqu\'un d\'autre.',

    // The pipeline every tenant starts with, named in the tenant's language
    // at provisioning (the pipelines migration). Renamed freely afterwards.
    'default_pipeline' => [
        'name' => 'Ventes',
        'stages' => [
            'new' => 'Nouveau',
            'contacted' => 'Contacté',
            'proposal' => 'Proposition',
            'won' => 'Gagné',
            'lost' => 'Perdu',
        ],
    ],
];
