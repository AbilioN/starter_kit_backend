<?php

// Simulated payments on an event (root docs/31 §4): charges, payment plans,
// and the messages the portal and the panel show for them. No money moves.
return [
    'simulated_decline' => 'Refus simulé',
    'errors' => [
        'charge_closed' => 'Ce paiement est déjà réglé ou annulé.',
        'charge_not_paid' => 'Seul un paiement réglé peut être marqué comme non réglé.',
        'plan_exists' => 'Cet événement a déjà des paiements. Annulez-les avant de créer un échéancier.',
        'payments_unavailable' => 'Les paiements ne sont pas disponibles ici.',
        'not_allowed' => 'Vous n\'êtes pas autorisé à modifier les paiements.',
    ],
    'validation' => [
        'unknown_charge' => 'L\'un de ces paiements n\'appartient pas à cet événement.',
        'deposit_date_required' => 'Indiquez la date d\'échéance de l\'acompte.',
        'balance_before_deposit' => 'Le solde ne peut pas être dû avant l\'acompte.',
        'plan_too_small' => 'Le total est trop faible pour être réparti en ces paiements.',
        'nothing_to_spread' => 'Un acompte de 100 % ne laisse rien pour les échéances.',
    ],
    'plan' => [
        'deposit' => 'Acompte',
        'instalment' => 'Échéance :n sur :count',
        'balance' => 'Solde',
    ],
    'notifications' => [
        'received_title' => 'Paiement reçu (simulé) : :event',
        'received_message' => ':client a payé :amount :currency pour « :description » (:event). Paiement simulé : aucun argent n\'a été reçu. Référence :reference.',
    ],
];
