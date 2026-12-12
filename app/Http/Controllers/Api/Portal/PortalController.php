<?php

namespace App\Http\Controllers\Api\Portal;

use App\Application\Platform\PlatformUrls;
use App\Application\Portal\PortalClient;
use App\Application\Portal\PortalEvents;
use App\Http\Controllers\Controller;
use App\Models\PlanElementType;
use App\Models\PlatformProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The customer portal's own screens (root docs/29 §5.7): who is signed in,
 * what the home screen shows, and the furniture palette.
 *
 * Every portal answer is the bare shape docs/29 lists, without the panel's
 * `{ success, data }` envelope, and every refusal is `{ message, code }`.
 */
class PortalController extends Controller
{
    public function __construct(
        private PortalEvents $events,
        private PlatformUrls $urls,
    ) {}

    public function me(Request $request): JsonResponse
    {
        $client = $this->client($request);
        $tenant = app('currentTenant');

        return response()->json([
            // A prospect has no user yet (root docs/32 §5.1): the contact's own.
            'name' => $client->user?->name ?? $client->contact->name,
            // The address the business knows; never the placeholder a user
            // gets when that address belongs to someone else's account.
            'email' => $client->contact->email ?? ($client->user === null || str_ends_with((string) $client->user->email, '@portal.invalid') ? null : $client->user->email),
            'locale' => app()->getLocale(),
            'relationship' => $client->relationship(),
            'contact' => ['id' => (string) $client->contact->id, 'name' => $client->contact->name],
            'business' => [
                'name' => PlatformProfile::query()->value('name') ?? $tenant->name,
                'logo_url' => $this->urls->publicFile($tenant->logo_path, $tenant->subdomain),
                'primary_color' => $tenant->theme_primary_color,
            ],
        ]);
    }

    /**
     * The screens, described by the server: clients render the types they
     * know, in order, and skip the rest — so a section added here reaches
     * both clients without a release.
     */
    public function home(Request $request): JsonResponse
    {
        $client = $this->client($request);
        $sections = [];

        // A prospect sees only their proposals (root docs/32 §5.1); a client
        // their events, and their proposals once there are any.
        if (! $client->isProspect()) {
            $sections[] = ['type' => 'events', 'title' => __('platform.portal.sections.events'), 'count' => $this->events->list($client)->count()];
        }

        $proposals = PortalProposalController::visible($client)->count();

        if ($proposals > 0) {
            $sections[] = ['type' => 'proposals', 'title' => __('proposals.portal.section'), 'count' => $proposals];
        }

        return response()->json(['sections' => $sections]);
    }

    /** The business's active furniture catalogue, for the palette when rearranging. */
    public function elementTypes(): JsonResponse
    {
        $types = PlanElementType::query()
            ->where('is_active', true)
            ->where('layer', 'furniture')
            ->orderBy('position')
            ->get();

        return response()->json($types->map(fn (PlanElementType $t) => [
            'key' => $t->key,
            'label' => $t->label(),
            'category' => $t->category,
            'kind' => $t->kind,
            'default_w' => $t->default_w,
            'default_h' => $t->default_h,
            'seat_rule' => $t->seat_rule,
            'style' => $t->style,
            'icon' => $t->icon,
            'defaults' => $t->defaults,
        ])->values());
    }

    private function client(Request $request): PortalClient
    {
        return $request->attributes->get(PortalClient::class);
    }
}
