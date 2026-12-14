<?php

use App\Http\Controllers\LeadForms\LeadFormPageController;
use Illuminate\Support\Facades\Route;

/*
| Lead forms on the tenant's own website (root docs/35 §3). Registered in
| bootstrap/app.php under /forms, behind tenant.identify and a coarse
| throttle, and deliberately outside the `web` group: no session, no cookie,
| no CSRF token (a cross-site iframe cannot keep one). The controller holds
| the per-form rate limit and the honeypot.
*/

Route::get('/{key}', [LeadFormPageController::class, 'show']);
Route::post('/{key}', [LeadFormPageController::class, 'submit']);
Route::get('/{key}/thanks', [LeadFormPageController::class, 'thanks']);
Route::get('/{key}/embed.js', [LeadFormPageController::class, 'embed']);
