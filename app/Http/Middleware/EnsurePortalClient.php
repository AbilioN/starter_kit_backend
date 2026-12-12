<?php

namespace App\Http\Middleware;

use App\Application\Portal\PortalClient;
use App\Domain\Platform\PlatformTokenException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `portal.client`: after `portal.auth`, the routes only a client reaches —
 * events, guests, seating, menus, payments. A prospect (root docs/32 §5.1)
 * gets the same 403 `not_a_client` as anyone else who is not one.
 */
class EnsurePortalClient
{
    public function handle(Request $request, Closure $next): Response
    {
        $client = $request->attributes->get(PortalClient::class);

        if (! $client instanceof PortalClient || $client->isProspect()) {
            throw new PlatformTokenException('not_a_client', 403);
        }

        return $next($request);
    }
}
