<?php

/*
|--------------------------------------------------------------------------
| Reminders and notices (root docs/33)
|--------------------------------------------------------------------------
|
| The product's rules. What each tenant chooses (which reminders, how long
| before) is its `reminders` setting, edited in Settings > Reminders.
|
*/

return [

    // Reminders go out only between these hours, in the tenant's time zone
    // (`app.timezone`): from `window_from`:00 up to, not including,
    // `window_to`:00. Nobody gets a deposit reminder at 03:00.
    'window_from' => (int) env('REMINDERS_WINDOW_FROM', 9),
    'window_to' => (int) env('REMINDERS_WINDOW_TO', 20),

    // An "after" reminder (lapsed, expired, overdue) is sent only this many
    // days after the moment it is about. Switching reminders on for a tenant
    // with old unpaid charges must not e-mail its customers about debts
    // months old, and neither must a scheduler that was off for a week.
    'stale_after_days' => 7,

    // Nothing goes out within this many hours of the record's creation: a
    // proposal sent with two days of validity gets no "expires soon" in the
    // same hour.
    'grace_hours' => 24,

];
