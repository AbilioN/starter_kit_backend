<?php

namespace App\Application\Sales;

use App\Models\Pipeline;
use Carbon\CarbonImmutable;

/**
 * What the sales dashboard is asked about (root docs/34 §3), validated.
 *
 * The period is whole local days in the tenant's zone: `from` is the start
 * of its first day and `until` the start of the day after its last, both
 * held in UTC, so every query compares instants the way they are stored.
 */
final class SalesFilters
{
    public const SOURCE = 'source';

    /** The website form a deal came through (root docs/35 §1.10). */
    public const FORM = 'form';

    public function __construct(
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $until,
        public readonly string $zone,
        public readonly ?Pipeline $pipeline,
        /** One person's figures, for a viewer who reads every deal. */
        public readonly ?string $personId,
        /** `source`, or `field:<num>` already checked against the catalogue. */
        public readonly string $groupBy,
    ) {}

    /** The first and last local day, as the screen shows them. */
    public function firstDay(): string
    {
        return $this->from->setTimezone($this->zone)->toDateString();
    }

    public function lastDay(): string
    {
        return $this->until->setTimezone($this->zone)->subDay()->toDateString();
    }

    /** @return array<int, string> every local month the period touches, `Y-m` */
    public function months(): array
    {
        $months = [];
        $month = $this->from->setTimezone($this->zone)->startOfMonth();
        $last = $this->until->setTimezone($this->zone)->subSecond()->startOfMonth();

        while ($month <= $last) {
            $months[] = $month->format('Y-m');
            $month = $month->addMonth();
        }

        return $months;
    }

    /** The local month of an instant stored in UTC. */
    public function monthOf(string $utc): string
    {
        return CarbonImmutable::parse($utc, 'UTC')->setTimezone($this->zone)->format('Y-m');
    }

    public function contains(?string $utc): bool
    {
        if ($utc === null) {
            return false;
        }

        $at = CarbonImmutable::parse($utc, 'UTC');

        return $at >= $this->from && $at < $this->until;
    }
}
