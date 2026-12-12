<?php

declare(strict_types=1);

// Eventos en un espacio: reservas, invitados y taquilla (docs/28 en la raíz).
return [
    'not_readable' => 'Este evento pertenece a un negocio asignado a otra persona.',
    'not_editable' => 'No puede modificar este evento.',
    'not_sellable' => 'No puede vender asientos de este evento.',
    'title_required' => 'Dé un nombre al evento.',
    'resource_retired' => 'Este espacio está retirado. Restáurelo antes de reservarlo.',
    'deal_lost' => 'Este negocio está perdido. Reábralo antes de reservar una fecha.',
    'layout_of_other_space' => 'Ese diseño pertenece a otro espacio.',
    'date_taken' => 'Estas fechas ya están ocupadas (:from a :to).',
    'date_taken_day' => 'Esta fecha ya está ocupada (:date).',
    'booking_released' => 'Esta reserva fue liberada. Reserve la fecha de nuevo.',
    'not_a_hold' => 'Solo una prerreserva puede prorrogarse.',
    'has_sales' => 'Aún hay una venta de asientos activa. Cancélela antes de liberar la fecha.|Aún hay :count ventas de asientos activas. Cancélelas antes de liberar la fecha.',
    'sold_seat_removed' => 'Este cambio elimina un asiento vendido. Cancele o mueva la venta primero.|Este cambio elimina :count asientos vendidos. Cancele o mueva las ventas primero.',
    'guests_lose_seat' => 'Un invitado pierde su asiento con este cambio.|:count invitados pierden su asiento con este cambio.',
    'guest_of_other_event' => 'Este invitado pertenece a otro evento.',
    'unknown_seat' => 'Este asiento no está en el plano del evento.',
    'unknown_seats' => 'Estos asientos no están en el plano del evento: :seats.',
    'seat_taken' => 'Este asiento ya está ocupado.',
    'seats_taken' => 'Este asiento ya está ocupado: :seats.|Estos asientos ya están ocupados: :seats.',
    'not_on_sale' => 'Los asientos de este evento no están a la venta.',
    'not_confirmed' => 'Los asientos solo se venden cuando la fecha está confirmada.',
    'no_price' => 'No hay precio para estas secciones: :sections.',
    'sale_cancelled' => 'Esta venta fue cancelada.',
];
