<?php

namespace App\Console\Commands;

use App\Application\UseCases\Platform\DeliverPlatformOutboxUseCase;
use App\Application\UseCases\Platform\PublicProfileUseCase;
use App\Application\UseCases\Tenant\RunForEachTenantUseCase;
use Illuminate\Console\Command;

/**
 * Takes the end-to-end test tenant out of the customer platform's directory.
 *
 * The browser suites (the panel's, the web portal's, the Flutter live test)
 * list the `e2e` tenant under throwaway names while they run, and they all
 * talk to the same local platform a person browses. Without this, the
 * directory on a developer's machine shows "Flutter hall mxkvwi3tti" and none
 * of the real tenants. The platform keeps a business across tenant resets
 * (its row is keyed by subdomain), so the tenant's own reset cannot clean it
 * on its own: it has to tell the platform.
 *
 * Run by `e2e:reset-tenant` and at the end of every suite's runner. It saves
 * the profile unlisted through the panel's own use case, then delivers the
 * tenant's outbox at once, so the directory is clean when the command
 * returns rather than at the next scheduler minute.
 *
 * Local and testing only, and only ever the one subdomain.
 */
class UnlistE2eTenantCommand extends Command
{
    protected $signature = 'e2e:unlist';

    protected $description = 'Take the end-to-end test tenant ("e2e") out of the platform directory (local and testing only)';

    public function handle(RunForEachTenantUseCase $runForEachTenant): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('e2e:unlist only runs in the local and testing environments.');

            return self::FAILURE;
        }

        $results = $runForEachTenant->execute(
            callback: function ($tenant) {
                app(PublicProfileUseCase::class)->save(['listed' => false, 'name' => $tenant->name], null);

                return app(DeliverPlatformOutboxUseCase::class)->execute($tenant->subdomain, limit: 50, budgetSeconds: 15);
            },
            subdomain: ResetE2eTenantCommand::SUBDOMAIN,
        );

        if ($results === []) {
            $this->warn('No e2e tenant: nothing to unlist.');

            return self::SUCCESS;
        }

        $result = $results[0];

        if ($result['status'] !== 'ok') {
            $this->error('Could not unlist the e2e tenant: '.$result['error']);

            return self::FAILURE;
        }

        $sent = $result['result']['sent'] ?? 0;
        $this->info($sent > 0
            ? 'The e2e tenant is out of the platform directory.'
            : 'The e2e tenant is unlisted here; the platform gets it with the next outbox delivery.');

        return self::SUCCESS;
    }
}
