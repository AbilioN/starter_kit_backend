<?php

// Simulated payments on an event (root docs/31 §4): charges, payment plans,
// and the messages the portal and the panel show for them. No money moves.
return [
    'simulated_decline' => 'Simulated decline',
    'errors' => [
        'charge_closed' => 'This charge is already paid or cancelled.',
        'charge_not_paid' => 'Only a paid charge can be marked as unpaid.',
        'plan_exists' => 'This event already has charges. Cancel them before building a payment plan.',
        'payments_unavailable' => 'Payments are not available here.',
        'not_allowed' => 'You are not allowed to change payments.',
    ],
    'validation' => [
        'unknown_charge' => 'One of these charges does not belong to this event.',
        'deposit_date_required' => 'Give the deposit a due date.',
        'balance_before_deposit' => 'The balance cannot be due before the deposit.',
        'plan_too_small' => 'The total is too small to split into these payments.',
        'nothing_to_spread' => 'A 100% deposit leaves nothing for instalments.',
    ],
    'plan' => [
        'deposit' => 'Deposit',
        'instalment' => 'Instalment :n of :count',
        'balance' => 'Balance',
    ],
    'notifications' => [
        'received_title' => 'Payment received (simulated): :event',
        'received_message' => ':client paid :amount :currency for ":description" (:event). Simulated payment: no money was received. Reference :reference.',
    ],
];
