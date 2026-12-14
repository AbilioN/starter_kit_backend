<?php

// Formularios de solicitudes en el sitio web del propio tenant (root docs/35).
return [
    'defaults' => [
        'title' => 'Pídanos información',
        'intro' => '',
        'submit_label' => 'Enviar',
        'success_message' => 'Gracias. Hemos recibido su solicitud y nos pondremos en contacto pronto.',
        'consent_label' => 'Acepto que mis datos se usen para responder a esta solicitud.',
    ],

    'fields' => [
        'name' => 'Nombre',
        'email' => 'Correo electrónico',
        'phone' => 'Teléfono',
        'organization' => 'Empresa u organización',
        'message' => 'Mensaje',
        'consent' => 'consentimiento',
    ],

    'page' => [
        'required' => 'obligatorio',
        'choose' => 'Elija…',
        'privacy' => 'Política de privacidad',
        'errors' => 'Revise los campos marcados abajo.',
        'contact_needed' => 'Indique un correo electrónico o un teléfono para que podamos responderle.',
        'too_many' => 'Demasiadas solicitudes desde esta conexión. Inténtelo de nuevo más tarde.',
        'unavailable_title' => 'Este formulario no está disponible',
        'unavailable_body' => 'Puede haberse desactivado o sustituido. Contacte directamente con la empresa.',
        'sent_title' => 'Solicitud enviada',
        'frame_title' => 'Formulario de contacto',
    ],

    'deal_title' => 'Solicitud de :name',
    'activity_no_message' => 'Envió el formulario «:form».',

    'notifications' => [
        'title' => 'Nueva solicitud de «:form»: :name',
        'message' => ':name escribió: «:excerpt»',
        'message_empty' => ':name envió el formulario.',
        'duplicate_email' => 'Posible duplicado: mismo correo que :other.',
        'duplicate_phone' => 'Posible duplicado: mismo teléfono que :other.',
    ],

    'email' => [
        'open' => 'Abrir en el panel',
        'footer' => 'Recibe este mensaje porque atiende las solicitudes de este formulario en :company. Puede cambiarse en Configuración, en Formularios de solicitudes.',
    ],

    'errors' => [
        'unknown_field' => 'Este campo no se puede usar en un formulario.',
        'duplicate_field' => 'Este campo está dos veces en el formulario.',
        'contact_field_needed' => 'Un formulario necesita un campo de correo o de teléfono, o nadie podrá responder.',
        'pipeline_inactive' => 'Este pipeline está retirado.',
        'admin_inactive' => 'Esta persona no está activa.',
        'no_pipeline' => 'No hay ningún pipeline activo para recibir solicitudes.',
    ],
];
