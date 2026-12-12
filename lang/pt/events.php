<?php

declare(strict_types=1);

// Eventos num espaço: reservas, convidados e bilheteira (docs/28 na raiz).
return [
    'not_readable' => 'Este evento pertence a um negócio atribuído a outra pessoa.',
    'not_editable' => 'Não pode alterar este evento.',
    'not_sellable' => 'Não pode vender lugares deste evento.',
    'title_required' => 'Dê um nome ao evento.',
    'resource_retired' => 'Este espaço está desativado. Reative-o antes de o reservar.',
    'deal_lost' => 'Este negócio está perdido. Reabra-o antes de reservar uma data.',
    'layout_of_other_space' => 'Esse layout pertence a outro espaço.',
    'date_taken' => 'Estas datas já estão ocupadas (:from a :to).',
    'date_taken_day' => 'Esta data já está ocupada (:date).',
    'booking_released' => 'Esta reserva foi libertada. Reserve a data de novo.',
    'not_a_hold' => 'Só uma pré-reserva pode ser prolongada.',
    'has_sales' => 'Ainda há uma venda de lugares ativa. Cancele-a antes de libertar a data.|Ainda há :count vendas de lugares ativas. Cancele-as antes de libertar a data.',
    'sold_seat_removed' => 'Esta alteração remove um lugar vendido. Cancele ou mude a venda primeiro.|Esta alteração remove :count lugares vendidos. Cancele ou mude as vendas primeiro.',
    'guests_lose_seat' => 'Um convidado perde o lugar com esta alteração.|:count convidados perdem o lugar com esta alteração.',
    'guest_of_other_event' => 'Este convidado pertence a outro evento.',
    'unknown_seat' => 'Este lugar não está na planta do evento.',
    'unknown_seats' => 'Estes lugares não estão na planta do evento: :seats.',
    'seat_taken' => 'Este lugar já está ocupado.',
    'seats_taken' => 'Este lugar já está ocupado: :seats.|Estes lugares já estão ocupados: :seats.',
    'not_on_sale' => 'Os lugares deste evento não estão à venda.',
    'not_confirmed' => 'Os lugares só se vendem depois de a data estar confirmada.',
    'no_price' => 'Não há preço para estes setores: :sections.',
    'sale_cancelled' => 'Esta venda foi cancelada.',
];
