<?php

declare(strict_types=1);

// Contacts, deals and pipelines (CrmConflictException and friends).
return [
    'last_active_stage' => 'This is the last active stage of its pipeline. Add another before retiring it.',
    'last_active_pipeline' => 'This is the last active pipeline. Add another before retiring it.',
    'default_pipeline_retire' => 'This is the default pipeline. Make another one the default before retiring it.',
    'default_pipeline_unset' => 'A tenant always has one default pipeline. Make another one the default instead.',
    'stage_has_deals' => 'One deal is still in this stage. Choose a stage to move it to.|:count deals are still in this stage. Choose a stage to move them to.',
    'move_target_invalid' => 'Choose a different, active stage to move the deals to.',
    'inactive_stage' => 'That stage is retired. Choose an active one.',
    'stage_order_mismatch' => 'The order must list every stage of this pipeline exactly once.',
    'contact_has_deals' => 'This contact has one deal. Delete it first.|This contact has :count deals. Delete them first.',
    'contact_is_client' => 'This contact is a client with access to the portal and cannot be deleted.',
    'activity_not_author' => 'Only the person who logged this entry can change or delete it.',
    'message_immutable' => 'A message is part of the conversation with the customer and cannot be changed or deleted.',
    'contact_not_readable' => 'This contact is assigned to someone else.',
    'deal_not_readable' => 'This deal is assigned to someone else.',

    // The pipeline every tenant starts with, named in the tenant's language
    // at provisioning (the pipelines migration). Renamed freely afterwards.
    'default_pipeline' => [
        'name' => 'Sales',
        'stages' => [
            'new' => 'New',
            'contacted' => 'Contacted',
            'proposal' => 'Proposal',
            'won' => 'Won',
            'lost' => 'Lost',
        ],
    ],
];
