<?php

/*
|--------------------------------------------------------------------------
| Payments on an event: simulated only
|--------------------------------------------------------------------------
|
| Root docs/31 §4. A client "pays" a charge in the portal and nothing moves:
| there is no gateway, no SDK, no webhook and no stored card. The provider
| behind App\Domain\Services\PaymentProviderInterface is the seam a real one
| would use one day; today the only one is `simulated`.
|
*/

return [

    'provider' => env('PAYMENTS_PROVIDER', 'simulated'),

    // With APP_ENV=production the simulated provider refuses (409
    // `payments_unavailable`), or a charge would read "paid" with no money
    // received. A demo installation that wants it anyway says so here.
    'simulated_in_production' => (bool) env('PAYMENTS_SIMULATED_IN_PRODUCTION', false),

];
