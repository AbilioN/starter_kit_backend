<?php

namespace Tests\Feature\Tenant;

use App\Application\Proposals\ProposalTemplates;
use App\Application\Reminders\ReminderTemplates;
use App\Console\Commands\ResetE2eTenantCommand;
use App\Models\Admin;
use App\Models\PlatformOutboxEvent;
use App\Models\PlatformProfile;
use App\Models\Template;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Tests\TenantTestCase;

/**
 * The command behind the admin panel's browser tests. It drops a database,
 * so what it refuses matters as much as what it does.
 */
class ResetE2eTenantCommandTest extends TenantTestCase
{
    private function useE2eDatabase(): string
    {
        $database = Tenant::where('subdomain', ResetE2eTenantCommand::SUBDOMAIN)->value('database_name');
        config(['database.connections.tenant.database' => $database]);
        DB::purge('tenant');

        return $database;
    }

    public function test_it_refuses_to_run_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->artisan('e2e:reset-tenant')->assertExitCode(1);

        $this->assertFalse(Tenant::where('subdomain', ResetE2eTenantCommand::SUBDOMAIN)->exists());
    }

    public function test_the_first_run_provisions_the_tenant_like_any_other(): void
    {
        $this->artisan('e2e:reset-tenant')->assertExitCode(0);

        $this->useE2eDatabase();

        $owner = Admin::where('email', ResetE2eTenantCommand::OWNER_EMAIL)->first();
        $this->assertNotNull($owner);
        $this->assertTrue((bool) $owner->is_tenant_owner);
        // The three system e-mails, and the proposal and reminder slots in
        // four languages (root docs/32 §3, docs/33 §5): the reset provisions
        // them like any tenant.
        $this->assertSame(3 + 4 * (count(ProposalTemplates::KEYS) + count(ReminderTemplates::keys())), Template::whereNotNull('key')->count());
    }

    public function test_a_reset_starts_a_fresh_database_and_drops_the_old_one(): void
    {
        $this->artisan('e2e:reset-tenant')->assertExitCode(0);
        $first = $this->useE2eDatabase();
        Template::create([
            'name' => 'Left by the last run', 'type' => 'sms', 'body_format' => 'text',
            'locale' => 'en', 'translation_group_id' => (string) \Illuminate\Support\Str::uuid(),
        ]);

        $this->artisan('e2e:reset-tenant')->assertExitCode(0);
        $second = $this->useE2eDatabase();

        $this->assertNotSame($first, $second);
        $this->assertFileDoesNotExist($first);
        $this->assertSame(1, Tenant::where('subdomain', ResetE2eTenantCommand::SUBDOMAIN)->count());
        $this->assertFalse(Template::where('name', 'Left by the last run')->exists());
        $this->assertTrue(Admin::where('email', ResetE2eTenantCommand::OWNER_EMAIL)->exists());
        // The three system e-mails, and the proposal and reminder slots in
        // four languages (root docs/32 §3, docs/33 §5): the reset provisions
        // them like any tenant.
        $this->assertSame(3 + 4 * (count(ProposalTemplates::KEYS) + count(ReminderTemplates::keys())), Template::whereNotNull('key')->count());
    }

    public function test_a_reset_takes_the_tenant_out_of_the_platform_directory(): void
    {
        $this->artisan('e2e:reset-tenant')->assertExitCode(0);
        $this->useE2eDatabase();

        // A suite lists it under a throwaway name while it runs...
        PlatformProfile::query()->update(['listed' => true, 'name' => 'Flutter hall x1']);

        // ...and the next reset (or the runner's own e2e:unlist) tells the
        // platform, which keeps the business across resets.
        $this->artisan('e2e:reset-tenant')->assertExitCode(0);
        $this->useE2eDatabase();

        $this->assertFalse((bool) PlatformProfile::query()->value('listed'));
        $event = PlatformOutboxEvent::query()->where('type', 'profile.published')->latest('created_at')->first();
        $this->assertNotNull($event);
        $this->assertFalse((bool) $event->payload['listed']);
        $this->assertSame('E2E', $event->payload['name']);
    }

    public function test_unlisting_refuses_to_run_in_production(): void
    {
        $this->artisan('e2e:reset-tenant')->assertExitCode(0);
        $this->app->detectEnvironment(fn () => 'production');

        $this->artisan('e2e:unlist')->assertExitCode(1);
    }
}
