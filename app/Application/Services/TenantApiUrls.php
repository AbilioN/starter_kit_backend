<?php

namespace App\Application\Services;

/**
 * An absolute address on this backend that names the current tenant, for
 * anything behind IdentifyTenant that is reached from outside the panel: a
 * served file, a lead form page (root docs/35 §3). APP_URL alone answers
 * "Tenant not found." Two forms, matching the two IdentifyTenant accepts and
 * the two the panel uses (`buildTenantApiOrigin` / `appendTenantQueryParam`):
 *
 * - the tenant's subdomain prefixed onto APP_URL's host, as in production;
 * - `?tenant=` on APP_URL, only in local/testing and only when the current
 *   request was not itself made on the tenant's subdomain.
 *
 * APP_URL explicitly, never url(): inside Docker that reads the proxied Host
 * header, which may omit the port.
 */
class TenantApiUrls
{
    /** @param string $path starting with `/`, e.g. `/forms/abc` */
    public function to(string $path): string
    {
        $base = rtrim((string) config('app.url'), '/');
        $tenant = app()->bound('currentTenant') ? app('currentTenant') : null;

        if ($tenant === null) {
            return $base.$path;
        }

        $onSubdomain = str_starts_with(request()->getHost(), $tenant->subdomain.'.');

        if (app()->environment(['local', 'testing']) && ! $onSubdomain) {
            return $base.$path.(str_contains($path, '?') ? '&' : '?').'tenant='.rawurlencode($tenant->subdomain);
        }

        $parts = parse_url($base);
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return ($parts['scheme'] ?? 'http').'://'.$tenant->subdomain.'.'.($parts['host'] ?? 'localhost').$port.$path;
    }
}
