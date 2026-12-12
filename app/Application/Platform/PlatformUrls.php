<?php

namespace App\Application\Platform;

/**
 * The CRM's addresses as the platform and its clients must use them
 * (root docs/29 §4.4): the public address of a tenant, never the internal
 * `http://webserver` the platform's server calls go to.
 */
class PlatformUrls
{
    /** `platform.public_base_url` with `{tenant}` replaced by the subdomain. */
    public function crmBaseUrl(string $subdomain): string
    {
        $base = (string) config('platform.public_base_url');

        return rtrim(str_replace('{tenant}', $subdomain, $base), '/');
    }

    /** A file on the public disk, as a browser outside reaches it. */
    public function publicFile(?string $path, string $subdomain): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        if (preg_match('#^https?://#', $path)) {
            return $path;
        }

        return $this->crmBaseUrl($subdomain).'/storage/'.ltrim($path, '/');
    }
}
