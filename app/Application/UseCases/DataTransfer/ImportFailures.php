<?php

namespace App\Application\UseCases\DataTransfer;

use App\Jobs\Middleware\EstablishTenantConnection;
use App\Models\DataImport;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Records that an import step died, so it never reads as work in progress.
 *
 * A job's `failed()` runs outside its middleware, so the tenant connection
 * is established here again — otherwise the row updated would be looked
 * for in whatever database the worker last used.
 *
 * The message kept on the row is generic. The real one goes to the log
 * with the request id, because an exception message can carry a cell's
 * contents or a SQL fragment, and the import row is shown on a screen.
 */
final class ImportFailures
{
    public static function markFailed(?string $tenantId, string $importId, ?Throwable $e, ?string $runToken = null): void
    {
        (new EstablishTenantConnection($tenantId))->handle(null, function () use ($importId, $e, $runToken) {
            Log::error('Data import step failed', ['import_id' => $importId, 'exception' => $e]);

            DataImport::query()
                ->whereKey($importId)
                ->whereIn('state', DataImport::WORKING)
                ->when($runToken !== null, fn ($q) => $q->where('run_token', $runToken))
                ->update([
                    'state' => DataImport::FAILED,
                    'error_message' => __('data-transfer.errors.step_failed'),
                    'updated_at' => now(),
                ]);
        });
    }
}
