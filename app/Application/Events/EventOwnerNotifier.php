<?php

namespace App\Application\Events;

use App\Application\Services\TenantLocales;
use App\Models\Admin;
use App\Models\Deal;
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
        $this->send($booking->deal, fn () => $make($booking), $what, ['booking_id' => (string) $booking->id]);
    }

    /**
     * The same recipient for something about a deal with or without an event
     * (a proposal, root docs/32 §4.2) — except `$exceptAdminId`, the person
     * who did it themselves.
     *
     * @param  callable(): Notification  $make
     */
    public function notifyForDeal(?Deal $deal, callable $make, string $what, ?string $exceptAdminId = null): void
    {
        $this->send($deal, $make, $what, ['deal_id' => (string) $deal?->id], $exceptAdminId);
    }

    /**
     * @param  callable(): Notification  $make
     * @param  array<string, string>  $context
     */
    private function send(?Deal $deal, callable $make, string $what, array $context, ?string $exceptAdminId = null): void
    {
        try {
            $admin = ($deal?->assigned_admin_id === null ? null : Admin::query()->where('is_active', true)->find($deal->assigned_admin_id))
                ?? Admin::query()->where('is_tenant_owner', true)->first();

            if ($admin === null || ($exceptAdminId !== null && (string) $admin->id === $exceptAdminId)) {
                return;
            }

            $locale = is_string($admin->locale) && $admin->locale !== '' ? $admin->locale : $this->locales->default();

            $admin->notify($make()->locale($locale));
        } catch (\Throwable $e) {
            Log::warning($what.' notification failed', [...$context, 'error' => $e->getMessage()]);
        }
    }
}
