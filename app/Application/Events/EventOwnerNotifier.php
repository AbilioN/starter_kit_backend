<?php

namespace App\Application\Events;

use App\Application\Services\TenantLocales;
use App\Models\Admin;
use App\Models\ResourceBooking;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;

/**
 * Tells whoever answers for an event that its client did something (root
 * docs/30 §4.4, docs/31 §4.4): the deal's assigned admin while they are
 * active, otherwise the tenant owner — in the recipient's own language,
 * else the tenant's default.
 *
 * Best effort, called after the commit: a failed notification never undoes
 * what the client did, and is logged rather than thrown.
 */
class EventOwnerNotifier
{
    public function __construct(private TenantLocales $locales) {}

    /** @param callable(ResourceBooking): Notification $make built in the recipient's language */
    public function notify(ResourceBooking $booking, callable $make, string $what): void
    {
        try {
            $deal = $booking->deal;
            $admin = ($deal?->assigned_admin_id === null ? null : Admin::query()->where('is_active', true)->find($deal->assigned_admin_id))
                ?? Admin::query()->where('is_tenant_owner', true)->first();

            if ($admin === null) {
                return;
            }

            $locale = is_string($admin->locale) && $admin->locale !== '' ? $admin->locale : $this->locales->default();

            $admin->notify($make($booking)->locale($locale));
        } catch (\Throwable $e) {
            Log::warning($what.' notification failed', ['booking_id' => (string) $booking->id, 'error' => $e->getMessage()]);
        }
    }
}
