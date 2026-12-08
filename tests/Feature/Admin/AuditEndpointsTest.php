<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Models\AuditLog;
use Laravel\Sanctum\Sanctum;
use Tests\TenantTestCase;

/**
 * The audit endpoints that take an id in the path.
 *
 * Every id in the product is a UUID, but `show`, `modelHistory` and
 * `userActivity` declared it `int`. PHP rejected the string before the action
 * ran, so opening the details of any audit entry answered 500. No test called
 * these routes, which is why the suite stayed green. Each test below uses a
 * real UUID, because that is what the panel sends.
 */
class AuditEndpointsTest extends TenantTestCase
{
    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsTenant('auditing');

        $this->admin = Admin::factory()->create(['is_super_admin' => true, 'is_active' => true]);
        Sanctum::actingAs($this->admin);
    }

    private function entry(array $overrides = []): AuditLog
    {
        return AuditLog::create($overrides + [
            'user_id' => $this->admin->id,
            'user_type' => 'Admin',
            'user_name' => $this->admin->name,
            'action' => 'updated',
            'model_type' => 'App\\Models\\User',
            'model_id' => '01a04a44-3451-73cc-90c5-816106cbe4d5',
            'old_values' => ['name' => 'Before'],
            'new_values' => ['name' => 'After'],
            'description' => 'User renamed',
            'created_at' => now(),
        ]);
    }

    public function test_one_entry_opens_by_its_uuid(): void
    {
        $entry = $this->entry();

        $this->getJson("/api/admin/audit/{$entry->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $entry->id)
            ->assertJsonPath('data.changes.new.name', 'After');
    }

    public function test_an_unknown_uuid_is_a_404_not_a_500(): void
    {
        $this->getJson('/api/admin/audit/01a00000-0000-7000-8000-000000000000')
            ->assertNotFound();
    }

    public function test_a_records_history_is_found_by_its_uuid(): void
    {
        $this->entry();
        $this->entry(['model_id' => '01a00000-0000-7000-8000-00000000ffff']);

        $type = rawurlencode('App\\Models\\User');

        $this->getJson("/api/admin/audit/model/{$type}/01a04a44-3451-73cc-90c5-816106cbe4d5")
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_a_persons_activity_is_found_by_their_uuid(): void
    {
        $this->entry();
        $this->entry(['user_id' => '01a00000-0000-7000-8000-00000000eeee']);

        $this->getJson("/api/admin/audit/user/admin/{$this->admin->id}")
            ->assertOk()
            ->assertJsonPath('pagination.total', 1);
    }
}
