<?php

declare(strict_types=1);

// Contacts, deals and pipelines (CrmConflictException and friends).
return [
    'last_active_stage' => 'Esta é a última etapa ativa do funil. Adicione outra antes de a desativar.',
    'last_active_pipeline' => 'Este é o último funil ativo. Adicione outro antes de o desativar.',
    'default_pipeline_retire' => 'Este é o funil padrão. Torne outro funil o padrão antes de o desativar.',
    'default_pipeline_unset' => 'Há sempre um funil padrão. Torne outro funil o padrão em vez disso.',
    'stage_has_deals' => 'Ainda há um negócio nesta etapa. Escolha uma etapa para onde o mover.|Ainda há :count negócios nesta etapa. Escolha uma etapa para onde os mover.',
    'move_target_invalid' => 'Escolha outra etapa, ativa, para onde mover os negócios.',
    'inactive_stage' => 'Essa etapa está desativada. Escolha uma etapa ativa.',
    'stage_order_mismatch' => 'A ordem deve incluir cada etapa deste funil exatamente uma vez.',
    'contact_has_deals' => 'Este contacto tem um negócio. Elimine-o primeiro.|Este contacto tem :count negócios. Elimine-os primeiro.',
    'contact_is_client' => 'Este contacto é um cliente com acesso ao portal e não pode ser eliminado.',
    'activity_not_author' => 'Só quem registou esta entrada a pode alterar ou eliminar.',
    'message_immutable' => 'Uma mensagem faz parte da conversa com o cliente e não pode ser alterada nem eliminada.',
    'contact_not_readable' => 'Este contacto está atribuído a outra pessoa.',
    'deal_not_readable' => 'Este negócio está atribuído a outra pessoa.',

    // The pipeline every tenant starts with, named in the tenant's language
    // at provisioning (the pipelines migration). Renamed freely afterwards.
    'default_pipeline' => [
        'name' => 'Vendas',
        'stages' => [
            'new' => 'Novo',
            'contacted' => 'Contactado',
            'proposal' => 'Proposta',
            'won' => 'Ganho',
            'lost' => 'Perdido',
        ],
    ],
];
