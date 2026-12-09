<?php

namespace App\Application\DataTransfer;

use Carbon\CarbonImmutable;

/** A parsed date, and whether the cell said what time of day. */
final class ParsedMoment
{
    public function __construct(
        public readonly CarbonImmutable $moment,
        public readonly bool $hasTime,
    ) {}
}
