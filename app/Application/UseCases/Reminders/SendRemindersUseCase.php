<?php

namespace App\Application\UseCases\Reminders;

use App\Application\Events\EventOwnerNotifier;
use App\Application\Platform\ConnectedTenant;
use App\Application\Reminders\DueReminder;
use App\Application\Reminders\ReminderCandidates;
use App\Application\Reminders\ReminderKinds;
use App\Application\Reminders\ReminderLedger;
use App\Application\Reminders\ReminderMessages;
use App\Application\Reminders\ReminderSettings;
use App\Application\Services\TenantClock;
use App\Models\ReminderDelivery;
use App\Models\Tenant;
use App\Notifications\RenderedEmailNotification;
use App\Notifications\ReminderNotification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Sends the reminders that are due in the connected tenant (root docs/33),
 * once each. Run hourly for every tenant by `reminders:send`.
 *
 * For each candidate (ReminderCandidates):
 * 1. it is due now (its window, its 24 hours of grace) and not in the
 *    ledger;
 * 2. its text is rendered BEFORE anything is written;
 * 3. one transaction claims the ledger row (insert or ignore: a second run
 *    finds it taken) and, for staff, writes the bell row;
 * 4. after the commit, the e-mail is queued. A customer e-mail that cannot
 *    be queued gives the claim back, so the next run sends it; a staff one
 *    is only logged, since the bell already told them.
 *
 * Nothing goes out outside the hours (`config/reminders.php`) in the
 * tenant's time zone. One reminder failing never stops the others.
 */
class SendRemindersUseCase
{
    public function __construct(
        private ReminderCandidates $candidates,
        private ReminderLedger $ledger,
        private ReminderMessages $messages,
        private ReminderSettings $settings,
        private EventOwnerNotifier $owners,
        private ConnectedTenant $tenants,
        private TenantClock $clock,
    ) {}

    /**
     * @return array{outside_hours: bool, sent: array<string, int>, planned: array<int, array{kind: string, subject_id: string, occurrence: string}>}
     *                                     `sent` counts per kind; with `$dryRun`, what WOULD go out, listed in `planned`
     */
    public function execute(bool $dryRun = false): array
    {
        $counts = array_fill_keys(ReminderKinds::ALL, 0);
        $planned = [];

        if (! $this->inHours($this->clock->now())) {
            return ['outside_hours' => true, 'sent' => $counts, 'planned' => []];
        }

        $tenant = $this->tenants->get();

        if ($tenant === null) {
            return ['outside_hours' => false, 'sent' => $counts, 'planned' => []];
        }

        $now = CarbonImmutable::now('UTC');
        $grace = max(0, (int) config('reminders.grace_hours', 24));

        foreach ($this->candidates->all($this->settings) as $reminder) {
            if (! $reminder->dueAt($now, $grace) || $this->ledger->sent($reminder)) {
                continue;
            }

            if ($dryRun) {
                $planned[] = ['kind' => $reminder->kind, 'subject_id' => $reminder->subjectId(), 'occurrence' => $reminder->occurrence];
                $counts[$reminder->kind]++;

                continue;
            }

            if ($this->deliver($reminder, $tenant)) {
                $counts[$reminder->kind]++;
            }
        }

        return ['outside_hours' => false, 'sent' => $counts, 'planned' => $planned];
    }

    private function inHours(CarbonImmutable $local): bool
    {
        $from = (int) config('reminders.window_from', 9);
        $to = (int) config('reminders.window_to', 20);

        return $local->hour >= $from && $local->hour < $to;
    }

    private function deliver(DueReminder $reminder, Tenant $tenant): bool
    {
        try {
            return $reminder->forCustomer() ? $this->toCustomer($reminder, $tenant) : $this->toStaff($reminder, $tenant);
        } catch (\Throwable $e) {
            Log::warning('Reminder failed', [
                'kind' => $reminder->kind,
                'subject_id' => $reminder->subjectId(),
                'occurrence' => $reminder->occurrence,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    private function toCustomer(DueReminder $reminder, Tenant $tenant): bool
    {
        $contact = $this->messages->contactOf($reminder);

        if ($contact === null || ! is_string($contact->email) || $contact->email === '') {
            return false;
        }

        $mail = $this->messages->customer($reminder, $contact, $tenant);
        $claim = DB::transaction(fn () => $this->ledger->claim($reminder, ReminderDelivery::CONTACT, (string) $contact->id));

        if ($claim === null) {
            return false;
        }

        try {
            Notification::route('mail', $contact->email)->notify(new RenderedEmailNotification($mail['subject'], $mail['body'], $tenant->name));
        } catch (\Throwable $e) {
            // Not queued: the next run tries again.
            $this->ledger->release($claim);

            throw $e;
        }

        return true;
    }

    private function toStaff(DueReminder $reminder, Tenant $tenant): bool
    {
        $admin = $this->owners->recipientFor($this->messages->dealOf($reminder));

        if ($admin === null) {
            return false;
        }

        $locale = $this->owners->languageOf($admin);
        $text = $this->messages->staff($reminder, $locale);
        $email = $this->settings->on('staff.email') && is_string($admin->email) && $admin->email !== ''
            ? $this->messages->staffEmail($text, $tenant, $locale)
            : null;

        $claimed = DB::transaction(function () use ($reminder, $admin, $text) {
            if ($this->ledger->claim($reminder, ReminderDelivery::ADMIN, (string) $admin->id) === null) {
                return false;
            }

            $admin->notify(new ReminderNotification($reminder->kind, $text['title'], $text['message'], $text['path']));

            return true;
        });

        if (! $claimed) {
            return false;
        }

        if ($email !== null) {
            try {
                Notification::route('mail', $admin->email)->notify(new RenderedEmailNotification($email['subject'], $email['body'], $tenant->name));
            } catch (\Throwable $e) {
                // The bell already told them; a second bell would be worse.
                Log::warning('Reminder e-mail to staff failed', ['kind' => $reminder->kind, 'subject_id' => $reminder->subjectId(), 'error' => $e->getMessage()]);
            }
        }

        return true;
    }
}
