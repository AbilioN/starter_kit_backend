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

    /**
     * A portal API address a client fetches with its token (a proposal's
     * PDF, root docs/32 §5.2): the public base, the path, and `?tenant=`
     * when the base does not name the tenant itself.
     */
    public function portalApi(string $subdomain, string $path): string
    {
        $tenantInHost = str_contains((string) config('platform.public_base_url'), '{tenant}');

        return $this->crmBaseUrl($subdomain).'/api/portal/v1/'.ltrim($path, '/')
            .($tenantInHost ? '' : '?tenant='.rawurlencode($subdomain));
    }

    /** The web portal's page for one of this business's proposals (root docs/32 §4.1). */
    public function portalProposal(string $subdomain, string $proposalId): string
    {
        return rtrim((string) config('platform.portal_web_url'), '/').'/b/'.rawurlencode($subdomain).'/proposals/'.rawurlencode($proposalId);
    }

    /**
     * The web portal's page for one of this business's events, on a tab
     * (`menu`, `payments`): the portal keeps the tab in the URL (root
     * docs/33 §2.3).
     */
    public function portalEvent(string $subdomain, string $bookingId, ?string $tab = null): string
    {
        return rtrim((string) config('platform.portal_web_url'), '/').'/b/'.rawurlencode($subdomain).'/events/'.rawurlencode($bookingId)
            .($tab === null ? '' : '?tab='.rawurlencode($tab));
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
