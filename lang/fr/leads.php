<?php

// Formulaires de demandes sur le site du tenant lui-même (root docs/35).
return [
    'defaults' => [
        'title' => 'Demandez-nous des informations',
        'intro' => '',
        'submit_label' => 'Envoyer',
        'success_message' => 'Merci. Nous avons bien reçu votre demande et reviendrons vers vous rapidement.',
        'consent_label' => 'J’accepte que mes données soient utilisées pour répondre à cette demande.',
    ],

    'fields' => [
        'name' => 'Nom',
        'email' => 'E-mail',
        'phone' => 'Téléphone',
        'organization' => 'Entreprise ou organisation',
        'message' => 'Message',
        'consent' => 'consentement',
    ],

    'page' => [
        'required' => 'obligatoire',
        'choose' => 'Choisir…',
        'privacy' => 'Politique de confidentialité',
        'errors' => 'Vérifiez les champs signalés ci-dessous.',
        'contact_needed' => 'Indiquez un e-mail ou un téléphone pour que nous puissions vous répondre.',
        'too_many' => 'Trop de demandes depuis cette connexion. Réessayez plus tard.',
        'unavailable_title' => 'Ce formulaire n’est pas disponible',
        'unavailable_body' => 'Il a peut-être été désactivé ou remplacé. Contactez directement l’entreprise.',
        'sent_title' => 'Demande envoyée',
        'frame_title' => 'Formulaire de contact',
    ],

    'deal_title' => 'Demande de :name',
    'activity_no_message' => 'A envoyé le formulaire « :form ».',

    'notifications' => [
        'title' => 'Nouvelle demande via « :form » : :name',
        'message' => ':name a écrit : « :excerpt »',
        'message_empty' => ':name a envoyé le formulaire.',
        'duplicate_email' => 'Doublon possible : même e-mail que :other.',
        'duplicate_phone' => 'Doublon possible : même téléphone que :other.',
    ],

    'email' => [
        'open' => 'Ouvrir dans le panneau',
        'footer' => 'Vous recevez ce message car vous traitez les demandes de ce formulaire chez :company. Modifiable dans Paramètres, sous Formulaires de demandes.',
    ],

    'errors' => [
        'unknown_field' => 'Ce champ ne peut pas être utilisé dans un formulaire.',
        'duplicate_field' => 'Ce champ figure deux fois dans le formulaire.',
        'contact_field_needed' => 'Un formulaire a besoin d’un champ e-mail ou téléphone, sinon personne ne peut répondre.',
        'pipeline_inactive' => 'Ce pipeline est retiré.',
        'admin_inactive' => 'Cette personne n’est pas active.',
        'no_pipeline' => 'Aucun pipeline actif pour recevoir les demandes.',
    ],
];
