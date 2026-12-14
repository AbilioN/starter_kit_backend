<?php

namespace App\Application\Reminders;

use App\Models\ReminderDelivery;
use Illuminate\Support\Str;

/**
 * The reminders sent (root docs/33 §3). The unique index on (kind, subject,
 * occurrence) is the guard: `claim()` inserts or ignores, and says whether
 * this caller is the one who sends.
 */
class ReminderLedger
{
    public function sent(DueReminder $reminder): bool
    {
        return ReminderDelivery::query()
            ->where('kind', $reminder->kind)
            ->where('subject_id', $reminder->subjectId())
            ->where('occurrence', $reminder->occurrence)
            ->exists();
    }

    /**
     * Records the reminder unless it is there already. Call inside the
     * transaction that also writes what the reminder delivers.
     *
     * @return string|null the new row's id; null when someone sent it already
     */
    public function claim(DueReminder $reminder, string $recipientType, ?string $recipientId): ?string
    {
        $id = (string) Str::uuid();

        $inserted = ReminderDelivery::query()->insertOrIgnore([
            'id' => $id,
            'kind' => $reminder->kind,
            'subject_id' => $reminder->subjectId(),
            'occurrence' => $reminder->occurrence,
            'recipient_type' => $recipientType,
            'recipient_id' => $recipientId,
            'created_at' => now(),
        ]);

        return $inserted > 0 ? $id : null;
    }

    /** Takes a claim back, so the next run sends it again. */
    public function release(string $id): void
    {
        ReminderDelivery::query()->whereKey($id)->delete();
    }

    /**
     * What each subject's recipients were told, newest first, for the
     * screens (root docs/33 §7).
     *
     * @param  array<int, string>  $subjectIds
     * @return array<string, array<int, array{kind: string, sent_at: string}>> subject id → reminders
     */
    public function forSubjects(array $subjectIds): array
    {
        if ($subjectIds === []) {
            return [];
        }

        $out = array_fill_keys($subjectIds, []);

        ReminderDelivery::query()
            ->whereIn('subject_id', $subjectIds)
            ->orderByDesc('created_at')
            ->get(['subject_id', 'kind', 'created_at'])
            ->each(function (ReminderDelivery $row) use (&$out) {
                $out[(string) $row->subject_id][] = [
                    'kind' => $row->kind,
                    'sent_at' => $row->created_at?->toIso8601String(),
                ];
            });

        return $out;
    }
}
