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
 * Except a **prospect** (root docs/32 §5.1): a contact linked to the account
 * that has no user yet and no ended access. They pass with no user, and
 * `portal.client` (EnsurePortalClient) refuses them every route but `/me`,
 * `/home` and their proposals, with the same 403 `not_a_client`.
 *
 * The request then acts as that tenant user, so SetLocale answers in the
 * language they chose and the audit log names them. Implements AuthenticatesRequests (a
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

        // A prospect (root docs/32 §5.1): linked, never matched, never ended.
        // They see their proposals; `portal.client` guards the rest.
        if ($contact !== null && $user === null && $contact->user_id === null && $contact->portal_ended_at === null) {
            $request->attributes->set(PortalClient::class, new PortalClient($contact, null));
            $request->attributes->set(SetLocale::CHOSEN, $this->chosenLanguage($request) ?? $contact->locale);

            return $next($request);
        }

        if ($contact === null || $user === null) {
            throw new PlatformTokenException('not_a_client', 403);
        }

        // The language this request answers in (root docs/31 §2.3), set on
        // the user for SetLocale to read next. Both portal clients send
        // Accept-Language as the language the person chose IN THE APP, so on
        // these routes — and only here — the header is a choice and comes
        // first; then the language the person chose for this business, then
        // the one the business knows them in; SetLocale falls back to the
        // tenant's default. In memory only, and marked clean, so that a save
        // of this user during the request can never persist it.
        $language = $this->chosenLanguage($request);

        if ($language !== null) {
            $user->locale = $language;
        } elseif (($user->locale === null || $user->locale === '') && $contact->locale !== null) {
            $user->locale = $contact->locale;
        }

        $user->syncOriginalAttribute('locale');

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

    /**
     * The header's first tag, reduced to its language (`pt-PT` → `pt`), when
     * the product speaks it; otherwise null and the header is ignored.
     */
    private function chosenLanguage(Request $request): ?string
    {
        $header = (string) $request->headers->get('Accept-Language', '');
        $first = trim(explode(';', explode(',', $header)[0])[0]);
        $language = strtolower(preg_split('/[-_]/', $first)[0] ?? '');

        return $language !== '' && in_array($language, (array) config('app.available_locales', []), true) ? $language : null;
    }
}
