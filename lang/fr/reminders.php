<?php

// Rappels et avis (root docs/33) : ce que l'équipe lit dans la cloche et,
// par défaut, par e-mail. Les e-mails aux clients sont les modèles du tenant.
return [
    'staff' => [
        'hold_expiring' => [
            'title' => 'Option bientôt expirée : :space, :date',
            'message' => ':event : l’option sur :space pour le :date expire le :when. Confirmez la réservation, sinon la date redevient libre.',
        ],
        'hold_lapsed' => [
            'title' => 'Option expirée : :space, :date',
            'message' => ':event : l’option sur :space pour le :date a expiré le :when. La date est de nouveau libre.',
        ],
        'proposal_expired' => [
            'title' => 'Proposition expirée : :number',
            'message' => ':client n’a pas répondu à la proposition :number (:title) avant le :valid_until.',
            'message_with_date' => ':client n’a pas répondu à la proposition :number (:title) avant le :valid_until. La date qu’elle réservait est de nouveau libre.',
        ],
        'charge_overdue' => [
            'title' => 'Paiement en retard : :event',
            'message' => ':client n’a pas réglé :description (:amount) pour :event, dû le :due_on.',
        ],
    ],
    'email' => [
        'open' => 'Ouvrir dans le panneau',
        'footer' => 'Vous recevez ce message en tant que responsable chez :company. Les rappels se règlent dans Paramètres, rubrique Rappels.',
    ],
];
