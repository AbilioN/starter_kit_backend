<?php

// Reminders and notices (root docs/33): what staff read in the bell and,
// by default, by e-mail. The customers' e-mails are the tenant's templates.
return [
    'staff' => [
        'hold_expiring' => [
            'title' => 'Hold ends soon: :space, :date',
            'message' => ':event: the hold on :space for :date ends on :when. Confirm the booking, or the date becomes free again.',
        ],
        'hold_lapsed' => [
            'title' => 'Hold lapsed: :space, :date',
            'message' => ':event: the hold on :space for :date lapsed on :when. The date is free again.',
        ],
        'proposal_expired' => [
            'title' => 'Proposal expired: :number',
            'message' => ':client did not answer :number (:title) by :valid_until.',
            'message_with_date' => ':client did not answer :number (:title) by :valid_until. The date it held is free again.',
        ],
        'charge_overdue' => [
            'title' => 'Payment overdue: :event',
            'message' => ':client has not paid :description (:amount) for :event, due on :due_on.',
        ],
    ],
    'email' => [
        'open' => 'Open in the panel',
        'footer' => 'You receive this as the person responsible at :company. Reminders are set in Settings, under Reminders.',
    ],
];
