<?php

declare(strict_types=1);

// La plataforma de clientes y el portal (docs/29 en la raíz).
return [
    'errors' => [
        'missing_token' => 'Esta solicitud no lleva ningún token.',
        'invalid_token' => 'El token no es válido.',
        'token_expired' => 'El token ha caducado.',
        'wrong_tenant' => 'El token se emitió para otra empresa.',
        'replayed' => 'Este token ya se ha usado.',
        'body_mismatch' => 'El cuerpo de la solicitud no coincide con su firma.',
        'subject_required' => 'Esta llamada debe hacerse en nombre de una persona.',
        'jwks_unavailable' => 'No se pueden obtener las claves de la plataforma en este momento. Inténtelo de nuevo en un momento.',
        'not_a_client' => 'No tiene acceso al portal de esta empresa.',
        'idempotency_key_required' => 'Se requiere la cabecera Idempotency-Key.',
        'contact_linked' => 'Este contacto ya está vinculado a otra cuenta.',
        'account_linked' => 'Esta cuenta ya está vinculada a otro contacto.',
        'invitation_not_found' => 'Esta invitación no se envió a este contacto.',
        'no_pipeline' => 'Esta empresa no tiene ningún pipeline activo para recibir el mensaje.',
        'not_listed' => 'Esta empresa no aparece en el directorio.',
        'not_adaptable' => 'El mobiliario de este espacio no se puede reorganizar desde el portal.',
        'module_off' => 'Esta función no está disponible para este evento.',
        'not_found' => 'No encontrado.',
        'method_not_allowed' => 'Este método no está permitido aquí.',
        'too_many_requests' => 'Demasiadas solicitudes. Inténtelo de nuevo dentro de un minuto.',
        'http_error' => 'No se pudo atender la solicitud.',
    ],

    'inquiry_deal_title' => 'Consulta de :name',

    'notifications' => [
        'inquiry_title' => 'Nueva consulta de :name',
        'inquiry_message' => ':name escribió a través de la plataforma: «:excerpt»',
    ],

    'invite' => [
        'no_email' => 'Añada una dirección de correo electrónico antes de invitar a este contacto.',
        'already_linked' => 'Este contacto ya tiene una cuenta en la plataforma.',
    ],

    'end' => [
        'not_a_client' => 'Este contacto no tiene acceso al portal.',
    ],

    'portal' => [
        'sections' => [
            'events' => 'Sus eventos',
        ],
    ],
];
