<?php

// Simulated payments on an event (root docs/31 §4): charges, payment plans,
// and the messages the portal and the panel show for them. No money moves.
return [
    'simulated_decline' => 'Rechazo simulado',
    'errors' => [
        'charge_closed' => 'Este cobro ya está pagado o cancelado.',
        'charge_not_paid' => 'Solo un cobro pagado puede marcarse como no pagado.',
        'plan_exists' => 'Este evento ya tiene cobros. Cancélalos antes de crear un plan de pagos.',
        'payments_unavailable' => 'Los pagos no están disponibles aquí.',
        'not_allowed' => 'No tienes permiso para cambiar los pagos.',
    ],
    'validation' => [
        'unknown_charge' => 'Uno de estos cobros no pertenece a este evento.',
        'deposit_date_required' => 'Indica la fecha de vencimiento de la señal.',
        'balance_before_deposit' => 'El saldo final no puede vencer antes que la señal.',
        'plan_too_small' => 'El total es demasiado pequeño para dividirlo en estos pagos.',
        'nothing_to_spread' => 'Una señal del 100% no deja nada para los plazos.',
    ],
    'plan' => [
        'deposit' => 'Señal',
        'instalment' => 'Plazo :n de :count',
        'balance' => 'Saldo final',
    ],
    'notifications' => [
        'received_title' => 'Pago recibido (simulado): :event',
        'received_message' => ':client pagó :amount :currency por ":description" (:event). Pago simulado: no se ha recibido dinero. Referencia :reference.',
    ],
];
