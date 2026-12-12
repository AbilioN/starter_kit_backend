<?php

declare(strict_types=1);

// Événements dans un espace : réservations, invités et billetterie (docs/28 à la racine).
return [
    'not_readable' => 'Cet événement appartient à une affaire attribuée à quelqu’un d’autre.',
    'not_editable' => 'Vous ne pouvez pas modifier cet événement.',
    'not_sellable' => 'Vous ne pouvez pas vendre de places pour cet événement.',
    'title_required' => 'Donnez un nom à l’événement.',
    'resource_retired' => 'Cet espace est retiré. Restaurez-le avant de le réserver.',
    'deal_lost' => 'Cette affaire est perdue. Rouvrez-la avant de réserver une date.',
    'layout_of_other_space' => 'Cette disposition appartient à un autre espace.',
    'date_taken' => 'Ces dates sont déjà prises (:from au :to).',
    'date_taken_day' => 'Cette date est déjà prise (:date).',
    'booking_released' => 'Cette réservation a été libérée. Réservez la date à nouveau.',
    'not_a_hold' => 'Seule une pré-réservation peut être prolongée.',
    'has_sales' => 'Une vente de places est encore active. Annulez-la avant de libérer la date.|:count ventes de places sont encore actives. Annulez-les avant de libérer la date.',
    'sold_seat_removed' => 'Cette modification supprime une place vendue. Annulez ou déplacez la vente d’abord.|Cette modification supprime :count places vendues. Annulez ou déplacez les ventes d’abord.',
    'guests_lose_seat' => 'Un invité perd sa place avec cette modification.|:count invités perdent leur place avec cette modification.',
    'guest_of_other_event' => 'Cet invité appartient à un autre événement.',
    'unknown_seat' => 'Cette place n’est pas dans le plan de l’événement.',
    'unknown_seats' => 'Ces places ne sont pas dans le plan de l’événement : :seats.',
    'seat_taken' => 'Quelqu’un occupe déjà cette place.',
    'seats_taken' => 'Cette place est déjà prise : :seats.|Ces places sont déjà prises : :seats.',
    'not_on_sale' => 'Les places de cet événement ne sont pas en vente.',
    'not_confirmed' => 'Les places ne se vendent qu’une fois la date confirmée.',
    'no_price' => 'Il n’y a pas de prix pour ces sections : :sections.',
    'sale_cancelled' => 'Cette vente a été annulée.',
];
