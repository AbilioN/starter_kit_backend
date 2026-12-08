<?php

namespace App\Http\Controllers\Api\Admin;

use App\Application\CustomFields\FieldViewerFactory;
use App\Application\Services\AdminFactory;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Application\UseCases\Routing\OptimizeRouteUseCase;
use App\Domain\Exceptions\AuthorizationException;
use App\Helpers\Settings;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Tenant;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Route optimisation, called from the server.
 *
 * Server-side is the point: it keeps the provider key out of the browser, lets
 * the usage ledger record what was actually spent instead of trusting the
 * client to report itself, and puts any future cache where every user of the
 * tenant shares it rather than one person's browser.
 */
class RouteController extends Controller
{
    public function __construct(
        private OptimizeRouteUseCase $optimizeRoute,
        private AuthorizeActionUseCase $authorize,
        private ProjectCustomFieldsUseCase $projector,
        private FieldViewerFactory $viewers,
    ) {}

    public function optimize(Request $request): JsonResponse
    {
        $admin = AdminFactory::createFromModel($request->user());
        $this->authorize->execute($admin, 'route-optimize');

        // The commercial gate, distinct from the RBAC one above. `route-optimize`
        // answers "may this person plan rounds"; this answers "did this
        // workspace buy the feature at all". Both are needed: MADCRM excludes
        // sales reps from routing on a tenant that pays for it, and that stays
        // expressible only while the two are separate.
        if (! Settings::isEnabled('features.route_optimization')) {
            return response()->json([
                'success' => false,
                'message' => 'Route optimisation is not included in this workspace\'s plan.',
                'error' => 'feature_disabled',
                'feature' => 'route_optimization',
            ], 403);
        }

        $data = $request->validate([
            'appointment_ids' => ['required', 'array', 'min:2'],
            'appointment_ids.*' => ['string'],
            'origin_appointment_id' => ['sometimes', 'nullable', 'string'],
            'destination_appointment_id' => ['sometimes', 'nullable', 'string'],
            'round_trip' => ['sometimes', 'boolean'],
        ]);

        // A route prints every stop's title and address, so a colleague's
        // appointment cannot be one of its stops (CRM roadmap 2.1). Refused,
        // not dropped: a route quietly missing a stop looks correct and sends
        // someone out with the wrong plan — the stance this use case already
        // takes on its caps.
        $viewer = $this->viewers->forAdmin($request->user());
        $private = Appointment::query()
            ->whereIn('id', $data['appointment_ids'])
            ->get()
            ->reject(fn (Appointment $a) => $this->projector->readable('appointments', $a, $viewer));

        if ($private->isNotEmpty()) {
            throw new AuthorizationException(
                'A route cannot include appointments from another person\'s agenda ('.$private->count().' selected).'
            );
        }

        try {
            $route = $this->optimizeRoute->execute(
                appointmentIds: $data['appointment_ids'],
                originId: $data['origin_appointment_id'] ?? null,
                destinationId: $data['destination_appointment_id'] ?? null,
                roundTrip: (bool) ($data['round_trip'] ?? false),
                tenant: app()->bound('currentTenant') ? app('currentTenant') : null,
                actorId: $request->user()->id,
                actorType: 'admin',
            );
        } catch (DomainException|RuntimeException $e) {
            // Caps and provider failures are answers, not crashes: the message
            // tells the person what to change (usually "select fewer stops").
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'data' => $route]);
    }
}
