<?php

namespace App\Application\Services;

/**
 * Addresses in the admin panel, for links that leave it (a staff reminder by
 * e-mail, root docs/33 §2.3).
 *
 * `app.frontend_url` with `{tenant}` replaced by the subdomain when it holds
 * one (a panel on tenant subdomains); otherwise `?tenant=<subdomain>` is
 * added, which the panel's plain-localhost fallback reads. The same
 * convention as `platform.public_base_url`.
 */
class PanelUrls
{
    /** @param string $path a panel path, `/events/<id>?tab=payments` */
    public function to(string $subdomain, string $path): string
    {
        $base = (string) config('app.frontend_url', 'http://localhost:3000');
        $named = str_contains($base, '{tenant}');
        $url = rtrim(str_replace('{tenant}', $subdomain, $base), '/').'/'.ltrim($path, '/');

        if ($named) {
            return $url;
        }

        return $url.(str_contains($url, '?') ? '&' : '?').'tenant='.rawurlencode($subdomain);
    }
}
