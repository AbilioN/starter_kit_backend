<?php

namespace App\Http\Middleware;

use App\Application\Portal\PortalClient;
use App\Domain\Platform\PlatformToken;
use App\Domain\Platform\PlatformTokenException;
use App\Domain\Services\PlatformTokenVerifierInterface;
use App\Http\Middleware\Concerns\ReadsPlatformToken;
use App\Models\Contact;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * `portal.auth`: a client of this business, in the portal (root docs/29 §5.7).
 *
 * The platform's portal token names the account (`sub`); the contact holding
 * that account must have a user (the match happened) and no ended access.
 * Otherwise 403 `not_a_client` — the same answer for "never a client" and
 * "no longer one", so the portal cannot be used to learn which.
 *
 * The request then acts as that tenant user, so SetLocale answers in their
 * language and the audit log names them. Implements AuthenticatesRequests (a
 * marker) so the priority list runs it after IdentifyTenant and BEFORE
 * SetLocale and ImpersonationGuard, which read the user it sets.
 */
class AuthenticatePortalClient implements AuthenticatesRequests
{
    use ReadsPlatformToken;

    public function __construct(private PlatformTokenVerifierInterface $verifier) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $this->verifiedToken($request, $this->verifier, PlatformToken::TYPE_PORTAL);

        if ($token->subject === null) {
            throw new PlatformTokenException('invalid_token');
        }

        $contact = Contact::query()->where('platform_account_id', $token->subject)->first();
        $user = $contact !== null && $contact->hasPortalAccess() ? User::query()->find($contact->user_id) : null;

        if ($contact === null || $user === null) {
            throw new PlatformTokenException('not_a_client', 403);
        }

        // The language the person chose for this business, else the one the
        // business knows them in. In memory only: SetLocale reads it next.
        if (($user->locale === null || $user->locale === '') && $contact->locale !== null) {
            $user->locale = $contact->locale;
        }

        // The `web` guard by name: its provider is the tenant's `users` table,
        // and a long-lived process (or a test) may have left another guard as
        // the default. The identity is this request's only: it is forgotten
        // once the response is built, because Sanctum consults `web` first and
        // would otherwise hand this person to the next request in the same
        // process.
        $previousGuard = Auth::getDefaultDriver();
        Auth::shouldUse('web');
        Auth::guard('web')->setUser($user);
        $request->setUserResolver(fn () => $user);
        $request->attributes->set(PortalClient::class, new PortalClient($contact, $user));

        try {
            return $next($request);
        } finally {
            Auth::guard('web')->forgetUser();
            Auth::shouldUse($previousGuard);
        }
    }
}
