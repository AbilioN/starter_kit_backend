<?php

declare(strict_types=1);

// Contacts, deals and pipelines (CrmConflictException and friends).
return [
    'last_active_stage' => 'Esta es la última etapa activa del embudo. Añade otra antes de desactivarla.',
    'last_active_pipeline' => 'Este es el último embudo activo. Añade otro antes de desactivarlo.',
    'default_pipeline_retire' => 'Este es el embudo predeterminado. Haz que otro sea el predeterminado antes de desactivarlo.',
    'default_pipeline_unset' => 'Siempre hay un embudo predeterminado. Haz que otro sea el predeterminado.',
    'stage_has_deals' => 'Todavía hay un negocio en esta etapa. Elige una etapa a la que moverlo.|Todavía hay :count negocios en esta etapa. Elige una etapa a la que moverlos.',
    'move_target_invalid' => 'Elige otra etapa, activa, a la que mover los negocios.',
    'inactive_stage' => 'Esa etapa está desactivada. Elige una etapa activa.',
    'stage_order_mismatch' => 'El orden debe incluir cada etapa de este embudo exactamente una vez.',
    'contact_has_deals' => 'Este contacto tiene un negocio. Elimínalo primero.|Este contacto tiene :count negocios. Elimínalos primero.',
    'contact_is_client' => 'Este contacto es un cliente con acceso al portal y no se puede eliminar.',
    'activity_not_author' => 'Solo quien registró esta entrada puede modificarla o eliminarla.',
    'message_immutable' => 'Un mensaje forma parte de la conversación con el cliente y no se puede modificar ni eliminar.',
    'contact_not_readable' => 'Este contacto está asignado a otra persona.',
    'deal_not_readable' => 'Este negocio está asignado a otra persona.',

    // The pipeline every tenant starts with, named in the tenant's language
    // at provisioning (the pipelines migration). Renamed freely afterwards.
    'default_pipeline' => [
        'name' => 'Ventas',
        'stages' => [
            'new' => 'Nuevo',
            'contacted' => 'Contactado',
            'proposal' => 'Propuesta',
            'won' => 'Ganado',
            'lost' => 'Perdido',
        ],
    ],
];
