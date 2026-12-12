<?php

declare(strict_types=1);

// La plateforme clients et le portail (docs/29 à la racine).
return [
    'errors' => [
        'missing_token' => 'Cette requête ne porte aucun jeton.',
        'invalid_token' => 'Le jeton n’est pas valide.',
        'token_expired' => 'Le jeton a expiré.',
        'wrong_tenant' => 'Le jeton a été émis pour une autre entreprise.',
        'replayed' => 'Ce jeton a déjà été utilisé.',
        'body_mismatch' => 'Le corps de la requête ne correspond pas à sa signature.',
        'subject_required' => 'Cet appel doit être fait au nom d’une personne.',
        'jwks_unavailable' => 'Les clés de la plateforme sont indisponibles pour le moment. Réessayez dans un instant.',
        'not_a_client' => 'Vous n’avez pas accès au portail de cette entreprise.',
        'idempotency_key_required' => 'L’en-tête Idempotency-Key est obligatoire.',
        'contact_linked' => 'Ce contact est déjà lié à un autre compte.',
        'account_linked' => 'Ce compte est déjà lié à un autre contact.',
        'invitation_not_found' => 'Cette invitation n’a pas été envoyée à ce contact.',
        'no_pipeline' => 'Cette entreprise n’a aucun pipeline actif pour recevoir le message.',
        'not_listed' => 'Cette entreprise n’est pas référencée.',
        'not_adaptable' => 'Le mobilier de cet espace ne peut pas être réorganisé depuis le portail.',
        'module_off' => 'Cette fonction n\'est pas disponible pour cet événement.',
        'not_found' => 'Introuvable.',
        'method_not_allowed' => 'Cette méthode n’est pas autorisée ici.',
        'too_many_requests' => 'Trop de requêtes. Réessayez dans une minute.',
        'http_error' => 'La requête n’a pas pu être traitée.',
    ],

    'inquiry_deal_title' => 'Demande de :name',

    'notifications' => [
        'inquiry_title' => 'Nouvelle demande de :name',
        'inquiry_message' => ':name a écrit via la plateforme : « :excerpt »',
    ],

    'invite' => [
        'no_email' => 'Ajoutez une adresse e-mail avant d’inviter ce contact.',
        'already_linked' => 'Ce contact a déjà un compte sur la plateforme.',
    ],

    'end' => [
        'not_a_client' => 'Ce contact n’a pas accès au portail.',
    ],

    'portal' => [
        'sections' => [
            'events' => 'Vos événements',
        ],
    ],
];
