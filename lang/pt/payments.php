<?php

// Simulated payments on an event (root docs/31 §4): charges, payment plans,
// and the messages the portal and the panel show for them. No money moves.
return [
    'simulated_decline' => 'Recusa simulada',
    'errors' => [
        'charge_closed' => 'Este pagamento já foi pago ou cancelado.',
        'charge_not_paid' => 'Só um pagamento pago pode ser marcado como não pago.',
        'plan_exists' => 'Este evento já tem pagamentos. Cancele-os antes de criar um plano de pagamentos.',
        'payments_unavailable' => 'Os pagamentos não estão disponíveis aqui.',
        'not_allowed' => 'Não tem permissão para alterar pagamentos.',
    ],
    'validation' => [
        'unknown_charge' => 'Um destes pagamentos não pertence a este evento.',
        'deposit_date_required' => 'Indique a data limite do sinal.',
        'balance_before_deposit' => 'O saldo final não pode vencer antes do sinal.',
        'plan_too_small' => 'O total é demasiado pequeno para ser dividido nestes pagamentos.',
        'nothing_to_spread' => 'Um sinal de 100% não deixa nada para as prestações.',
    ],
    'plan' => [
        'deposit' => 'Sinal',
        'instalment' => 'Prestação :n de :count',
        'balance' => 'Saldo final',
    ],
    'notifications' => [
        'received_title' => 'Pagamento recebido (simulado): :event',
        'received_message' => ':client pagou :amount :currency por ":description" (:event). Pagamento simulado: não foi recebido dinheiro. Referência :reference.',
    ],
];
