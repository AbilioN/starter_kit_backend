<?php

namespace App\Application\Reminders;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One reminder that may go out (root docs/33 §2): what it is about, the
 * window it may go out in, and the moment its 24 hours of grace count from.
 *
 * Built by ReminderCandidates, which knows each kind's rule; whether it
 * goes out NOW (the window, the hours, the grace, the ledger) is decided by
 * SendRemindersUseCase alone.
 */
final class DueReminder
{
    public function __construct(
        public readonly string $kind,
        public readonly Model $subject,
        public readonly string $occurrence,
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $until,
        public readonly CarbonImmutable $anchor,
    ) {}

    public function subjectId(): string
    {
        return (string) $this->subject->getKey();
    }

    public function forCustomer(): bool
    {
        return str_starts_with($this->kind, 'customer.');
    }

    /** Due at `$now`: inside its window, and past its grace. */
    public function dueAt(CarbonImmutable $now, int $graceHours): bool
    {
        return $now->greaterThanOrEqualTo($this->from)
            && $now->lessThan($this->until)
            && $now->greaterThanOrEqualTo($this->anchor->addHours($graceHours));
    }
}
