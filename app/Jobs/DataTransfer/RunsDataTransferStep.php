<?php

namespace App\Jobs\DataTransfer;

use App\Jobs\Middleware\EstablishTenantConnection;

/**
 * What every import and export job shares.
 *
 * The tenant id travels in EVERY job of a chain, not only the first: a job
 * dispatched from inside a job has no request and no `currentTenant`, and
 * without the id the next link would run against whatever database the
 * worker's previous job left connected.
 *
 * The timeout stays under the redis connection's `retry_after` (90 s), so a
 * slow chunk is killed and retried rather than handed to a second worker
 * while the first is still writing.
 */
trait RunsDataTransferStep
{
    public int $tries = 3;

    public int $timeout = 80;

    public function backoff(): array
    {
        return [5, 30];
    }

    public function middleware(): array
    {
        return [new EstablishTenantConnection($this->tenantId)];
    }

    private function useDataTransferQueue(): void
    {
        $this->onQueue((string) config('data_transfer.queue', 'data-transfer'));
    }
}
