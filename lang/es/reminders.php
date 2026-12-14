<?php

// Recordatorios y avisos (root docs/33): lo que el equipo lee en la campana
// y, por defecto, por correo. Los correos a clientes son plantillas del tenant.
return [
    'staff' => [
        'hold_expiring' => [
            'title' => 'Reserva a punto de vencer: :space, :date',
            'message' => ':event: la reserva de :space para el :date vence el :when. Confírmela, o la fecha quedará libre de nuevo.',
        ],
        'hold_lapsed' => [
            'title' => 'Reserva vencida: :space, :date',
            'message' => ':event: la reserva de :space para el :date venció el :when. La fecha vuelve a estar libre.',
        ],
        'proposal_expired' => [
            'title' => 'Propuesta caducada: :number',
            'message' => ':client no respondió a la propuesta :number (:title) antes del :valid_until.',
            'message_with_date' => ':client no respondió a la propuesta :number (:title) antes del :valid_until. La fecha que reservaba vuelve a estar libre.',
        ],
        'charge_overdue' => [
            'title' => 'Pago vencido: :event',
            'message' => ':client no ha pagado :description (:amount) de :event, con vencimiento el :due_on.',
        ],
    ],
    'email' => [
        'open' => 'Abrir en el panel',
        'footer' => 'Recibe este mensaje como persona responsable en :company. Los recordatorios se ajustan en Configuración, en Recordatorios.',
    ],
];
