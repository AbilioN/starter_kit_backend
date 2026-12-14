<?php

namespace Tests\Feature\Reminders;

use App\Application\Reminders\ReminderSettings;
use App\Helpers\Settings;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Crm\CrmTestCase;

/** Settings > Reminders (root docs/33 §4, §7). */
class ReminderSettingsTest extends CrmTestCase
{
    public function test_the_settings_start_switched_on_and_carry_the_products_rules(): void
    {
        Sanctum::actingAs($this->adminWith(['setting-read']));

        $this->getJson('/api/admin/reminder-settings')
            ->assertOk()
            ->assertJsonPath('data.customer', ReminderSettings::DEFAULTS['customer'])
            ->assertJsonPath('data.staff', ReminderSettings::DEFAULTS['staff'])
            ->assertJsonPath('data.window', ['from' => 9, 'to' => 20])
            ->assertJsonPath('data.stale_after_days', 7)
            ->assertJsonPath('data.limits', ReminderSettings::MAX);
    }

    public function test_a_partial_update_keeps_the_rest_and_out_of_range_is_refused(): void
    {
        Sanctum::actingAs($this->adminWith(['setting-read', 'setting-update']));

        $this->putJson('/api/admin/reminder-settings', ['customer' => ['charge_due_days' => 10], 'staff' => ['email' => false]])
            ->assertOk()
            ->assertJsonPath('data.customer.charge_due_days', 10)
            ->assertJsonPath('data.customer.proposal_expiring_days', 3)
            ->assertJsonPath('data.staff.email', false)
            ->assertJsonPath('data.staff.hold_lapsed', true);

        $this->putJson('/api/admin/reminder-settings', ['staff' => ['hold_expiring_hours' => 721]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('staff.hold_expiring_hours');
        $this->putJson('/api/admin/reminder-settings', ['customer' => ['charge_overdue' => 'maybe']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('customer.charge_overdue');

        $this->getJson('/api/admin/reminder-settings')->assertJsonPath('data.customer.charge_due_days', 10);
    }

    public function test_a_stored_value_out_of_range_is_clamped_and_unknown_keys_dropped(): void
    {
        Settings::set(ReminderSettings::KEY, ['customer' => ['charge_due_days' => 999, 'surprise' => 1], 'staff' => ['email' => 'no']]);
        Sanctum::actingAs($this->adminWith(['setting-read']));

        $this->getJson('/api/admin/reminder-settings')
            ->assertOk()
            ->assertJsonPath('data.customer.charge_due_days', 60)
            ->assertJsonMissingPath('data.customer.surprise')
            ->assertJsonPath('data.staff.email', false);
    }

    public function test_reading_needs_setting_read_and_changing_needs_setting_update(): void
    {
        Sanctum::actingAs($this->adminWith(['contact-read']));
        $this->getJson('/api/admin/reminder-settings')->assertForbidden();

        Sanctum::actingAs($this->adminWith(['setting-read'], 'reader'));
        $this->putJson('/api/admin/reminder-settings', ['staff' => ['email' => false]])->assertForbidden();
    }
}
