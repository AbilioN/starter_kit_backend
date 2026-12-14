<?php

namespace Tests\Feature\Reminders;

use App\Application\Reminders\ReminderSettings;
use App\Application\UseCases\Reminders\SendRemindersUseCase;
use App\Models\Admin;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\PaymentCharge;
use App\Models\ResourceBooking;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Feature\Proposals\ProposalsTestCase;

/**
 * Reminders and notices (root docs/33). The tenant lives in São Paulo
 * (UTC−3, no summer time), so a day boundary or an hour of the window
 * computed in UTC by mistake shows up as a failure.
 */
abstract class RemindersTestCase extends ProposalsTestCase
{
    protected const ZONE = 'America/Sao_Paulo';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        config(['platform.portal_web_url' => 'https://portal.test', 'app.frontend_url' => 'http://panel.test']);

        DB::connection('tenant')->table('settings')->insert([
            'id' => (string) Str::uuid(),
            'key' => 'app.timezone',
            'value' => self::ZONE,
            'type' => 'string',
            'group' => 'general',
            'label' => 'Timezone',
            'is_public' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    /**
     * Sets the clock to a local time in the tenant's zone. The instant is
     * held in UTC, as the app's clock always is: a test clock in another
     * zone would have timestamps written as that zone's wall time.
     */
    protected function at(string $local): void
    {
        $now = CarbonImmutable::parse($local, self::ZONE)->utc();
        Carbon::setTestNow($now);
        CarbonImmutable::setTestNow($now);
    }

    /** @return array{outside_hours: bool, sent: array<string, int>, planned: array<int, array<string, string>>} */
    protected function sendDue(bool $dryRun = false): array
    {
        return app(SendRemindersUseCase::class)->execute($dryRun);
    }

    /** @param array<string, array<string, int|bool>> $settings */
    protected function remind(array $settings): void
    {
        app(ReminderSettings::class)->save($settings);
    }

    /** The tenant owner: who hears when a deal has nobody assigned. */
    protected function owner(): Admin
    {
        return Admin::factory()->create(['is_tenant_owner' => true, 'is_active' => true, 'is_super_admin' => false]);
    }

    /**
     * A client's confirmed event with the payments module on and the menu
     * off, so only charge reminders can concern it.
     *
     * @return array{0: Contact, 1: Deal, 2: string, 3: ResourceBooking}
     */
    protected function payingEvent(string $name = 'Ana Lima', ?string $locale = null, string $date = '2027-06-12'): array
    {
        [$contact, $deal, $account] = $this->client($name, $locale);
        $this->menuOn($deal, ['menu' => false, 'payments' => true]);
        [$space, $layout] = $this->labelledVenue();

        return [$contact, $deal, $account, $this->book($space, $deal, $date, $layout)];
    }

    protected function charge(ResourceBooking $event, string $amount, string $dueOn, string $description = 'Deposit'): PaymentCharge
    {
        return PaymentCharge::create([
            'booking_id' => $event->id,
            'description' => $description,
            'amount' => $amount,
            'currency' => 'EUR',
            'due_on' => $dueOn,
            'state' => PaymentCharge::PENDING,
            'position' => 0,
        ]);
    }
}
