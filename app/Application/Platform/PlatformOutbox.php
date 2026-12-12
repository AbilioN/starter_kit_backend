<?php

namespace App\Application\Platform;

use App\Jobs\DeliverPlatformOutbox;
use App\Models\PlatformOutboxEvent;

/**
 * Writes an event for the platform (root docs/29 §5.3).
 *
 * Call it INSIDE the transaction of the change it announces: the row is then
 * committed with the change or not at all, so a change can never be saved
 * and its webhook lost. Delivery is queued after the commit (and a
 * scheduled sweep catches anything the queue missed); with the platform
 * switched off the row is written and never sent.
 */
class PlatformOutbox
{
    /** @param array<string, mixed> $data */
    public function record(string $type, array $data): PlatformOutboxEvent
    {
        $event = PlatformOutboxEvent::create([
            'type' => $type,
            'payload' => $data,
            'attempts' => 0,
        ]);

        if (config('platform.enabled')) {
            $tenantId = $this->tenantId();

            if ($tenantId !== null) {
                DeliverPlatformOutbox::dispatch($tenantId)->afterCommit();
            }
        }

        return $event;
    }

    /** The tenant whose database this is (see ConnectedTenant). */
    private function tenantId(): ?string
    {
        $id = app(ConnectedTenant::class)->get()?->id;

        return $id === null ? null : (string) $id;
    }
}
