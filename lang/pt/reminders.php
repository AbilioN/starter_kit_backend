<?php

// Lembretes e avisos (root docs/33): o que a equipa lê no sino e, por
// omissão, por e-mail. Os e-mails dos clientes são os templates do tenant.
return [
    'staff' => [
        'hold_expiring' => [
            'title' => 'Reserva a expirar: :space, :date',
            'message' => ':event: a reserva de :space para :date expira a :when. Confirme-a, ou a data volta a ficar livre.',
        ],
        'hold_lapsed' => [
            'title' => 'Reserva expirada: :space, :date',
            'message' => ':event: a reserva de :space para :date expirou a :when. A data está livre outra vez.',
        ],
        'proposal_expired' => [
            'title' => 'Proposta expirada: :number',
            'message' => ':client não respondeu à proposta :number (:title) até :valid_until.',
            'message_with_date' => ':client não respondeu à proposta :number (:title) até :valid_until. A data que reservava está livre outra vez.',
        ],
        'charge_overdue' => [
            'title' => 'Pagamento em atraso: :event',
            'message' => ':client ainda não pagou :description (:amount) de :event, com vencimento a :due_on.',
        ],
    ],
    'email' => [
        'open' => 'Abrir no painel',
        'footer' => 'Recebe esta mensagem por ser a pessoa responsável em :company. Os lembretes alteram-se em Configurações, em Lembretes.',
    ],
];
