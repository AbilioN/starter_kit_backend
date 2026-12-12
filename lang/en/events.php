<?php

declare(strict_types=1);

// Events on a space: bookings, guests and the box office (root docs/28).
return [
    'not_readable' => 'This event belongs to a deal assigned to someone else.',
    'not_editable' => 'You cannot change this event.',
    'not_sellable' => 'You cannot sell seats for this event.',
    'title_required' => 'Give the event a name.',
    'resource_retired' => 'This space is retired. Restore it before booking it.',
    'deal_lost' => 'This deal is lost. Reopen it before booking a date for it.',
    'layout_of_other_space' => 'That layout belongs to another space.',
    'date_taken' => 'These dates are already taken (:from to :to).',
    'date_taken_day' => 'This date is already taken (:date).',
    'booking_released' => 'This booking was released. Book the date again.',
    'not_a_hold' => 'Only a held booking can have its hold extended.',
    'has_sales' => 'One seat sale is still active. Cancel it before releasing the date.|:count seat sales are still active. Cancel them before releasing the date.',
    'sold_seat_removed' => 'This change removes a sold seat. Cancel or move the sale first.|This change removes :count sold seats. Cancel or move the sales first.',
    'guests_lose_seat' => 'One guest loses their seat with this change.|:count guests lose their seats with this change.',
    'guest_of_other_event' => 'This guest belongs to another event.',
    'unknown_seat' => 'This seat is not in the event\'s plan.',
    'unknown_seats' => 'These seats are not in the event\'s plan: :seats.',
    'seat_taken' => 'Someone already sits in this seat.',
    'seats_taken' => 'This seat is already taken: :seats.|These seats are already taken: :seats.',
    'not_on_sale' => 'Seats are not on sale for this event.',
    'not_confirmed' => 'Seats are sold only once the date is confirmed.',
    'no_price' => 'There is no price for these sections: :sections.',
    'sale_cancelled' => 'This sale was cancelled.',
];
