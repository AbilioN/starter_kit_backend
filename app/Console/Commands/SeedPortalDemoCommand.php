<?php

namespace App\Console\Commands;

use App\Application\Services\TenantLocales;
use App\Application\UseCases\Tenant\RunForEachTenantUseCase;
use Database\Seeders\PortalDemoSeeder;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\App;

/**
 * Portal customers ready to log in with (root docs/29): the CRM half of the
 * demo, beside `npm run db:seed` in starter_kit_platform, which makes the
 * accounts and their links. The two meet on fixed ids (PortalDemoSeeder).
 *
 * tenant-a gets a client with a confirmed wedding, tenant-b an interested
 * person's inquiry; both are listed in the directory. Safe to run again:
 * what exists is kept, nothing is duplicated.
 *
 * Local and testing only, with no way around it: it invents customers,
 * links them to platform accounts whose password is in the README, and
 * moves a deal to a stage that grants the portal.
 */
class SeedPortalDemoCommand extends Command
{
    protected $signature = 'portal:seed-demo
        {--portal-url=http://localhost:3005 : Where the web portal runs, for the summary}';

    protected $description = 'Seed the customer portal demo: a client in tenant-a, an interested person in tenant-b';

    public function handle(RunForEachTenantUseCase $runForEachTenant): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('portal:seed-demo creates demo customers linked to accounts with a known password and only runs in the local and testing environments.');

            return self::FAILURE;
        }

        $seeded = [];
        $failed = 0;

        foreach (PortalDemoSeeder::TENANTS as $subdomain => $part) {
            try {
                [$result] = $runForEachTenant->execute(fn () => $this->inTenantLanguage(
                    fn () => $part === 'client' ? app(PortalDemoSeeder::class)->client() : app(PortalDemoSeeder::class)->interested(),
                ), $subdomain);
            } catch (DomainException $e) {
                $result = ['status' => 'failed', 'error' => $e->getMessage()];
            }

            if ($result['status'] === 'ok') {
                $seeded[$subdomain] = $result['result'];
                $this->line("  [{$subdomain}] seeded");
            } else {
                $failed++;
                $this->error("  [{$subdomain}] FAILED: ".($result['error'] ?? 'unknown'));
            }
        }

        $this->summary($seeded);

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * What a request in this tenant would answer in (SetLocale's tenant
     * default): the inquiry's deal title and the plan's descriptions are
     * written in it.
     */
    private function inTenantLanguage(callable $seed): mixed
    {
        $before = App::getLocale();
        App::setLocale(app(TenantLocales::class)->default());

        try {
            return $seed();
        } finally {
            App::setLocale($before);
        }
    }

    /** @param array<string, array<string, mixed>> $seeded */
    private function summary(array $seeded): void
    {
        $url = rtrim((string) $this->option('portal-url'), '/');

        $this->newLine();
        $this->info("Portal demo logins at {$url} (password: password123):");

        if (isset($seeded['tenant-a'])) {
            $a = $seeded['tenant-a'];
            $paid = count(array_filter($a['charges'], fn ($c) => $c['state'] === 'paid'));
            $this->line('  cliente@demo.test      Ana, CLIENT of tenant-a: "'.$a['deal'].'" ('.$a['event_state'].', '.$a['event_date'].') in "'.$a['space'].'" (adaptable);');
            $this->line("                         {$a['guests']} guests, {$a['seated']} seated; menu {$a['menu_state']} to finish and send by {$a['menu_closes_on']};");
            $this->line('                         '.count($a['charges'])." charges, {$paid} paid (deposit, ".PortalDemoSeeder::DEPOSIT_REFERENCE.').');
        }

        if (isset($seeded['tenant-b'])) {
            $b = $seeded['tenant-b'];
            $who = $b['is_client'] ? 'Bruno, now a CLIENT of tenant-b' : 'Bruno, INTERESTED in tenant-b (a prospect)';
            $this->line("  interessado@demo.test  {$who}: his inquiry (\"{$b['deal']}\", stage {$b['stage']});");

            if ($b['proposal'] !== null) {
                $p = $b['proposal'];
                $this->line("                         proposal {$p['number']} {$p['state']}: {$p['total']}, dinner on {$p['event_date']}, valid until {$p['valid_until']}.");
            }
        }

        $this->line('  novo@demo.test         Carla, no business yet: the directory (tenant-a in Lisboa, tenant-b in Porto).');
        $this->newLine();
        $this->line('The accounts themselves come from `npm run db:seed` in starter_kit_platform.');
        $this->line('Send the outbox now rather than waiting for the scheduler: php artisan platform:deliver-outbox --tenant=tenant-a (and tenant-b).');
    }
}
