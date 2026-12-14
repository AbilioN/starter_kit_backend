<?php

namespace App\Application\Services;

use App\Helpers\Settings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Time as the tenant reads it: its time zone (`app.timezone`, else the
 * app's), and day boundaries in that zone.
 *
 * A zone the setting names but PHP does not know reads as UTC rather than
 * throwing, as Proposal::today() and EventCharges::today() already do.
 */
class TenantClock
{
    private ?string $zone = null;

    public function zone(): string
    {
        if ($this->zone === null) {
            $zone = (string) (Settings::get('app.timezone') ?: config('app.timezone', 'UTC'));

            try {
                new \DateTimeZone($zone);
            } catch (\Throwable) {
                $zone = 'UTC';
            }

            $this->zone = $zone;
        }

        return $this->zone;
    }

    /** Now, in the tenant's zone. */
    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now($this->zone());
    }

    /** The first instant of that calendar day in the tenant's zone, `$days` later (or earlier). */
    public function startOfDay(CarbonInterface|string $date, int $days = 0): CarbonImmutable
    {
        $day = $date instanceof CarbonInterface ? $date->format('Y-m-d') : substr($date, 0, 10);

        return CarbonImmutable::parse($day, $this->zone())->addDays($days)->startOfDay();
    }

    /** The instant in the tenant's zone, for showing it. */
    public function local(CarbonInterface $instant): CarbonImmutable
    {
        return CarbonImmutable::instance($instant)->setTimezone($this->zone());
    }
}
