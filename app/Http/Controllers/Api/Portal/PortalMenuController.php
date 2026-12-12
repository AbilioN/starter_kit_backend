<?php

namespace App\Http\Controllers\Api\Portal;

use App\Application\Menus\EventMenus;
use App\Application\Menus\EventMenuView;
use App\Application\Portal\PortalClient;
use App\Application\Portal\PortalEvents;
use App\Application\UseCases\Menus\ChangeEventMenuUseCase;
use App\Http\Controllers\Concerns\ReadsMenuInput;
use App\Http\Controllers\Controller;
use App\Models\ResourceBooking;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A client choosing their event's menu (root docs/30 §4.6), through the
 * same use case and rules as staff — plus the client's lock: once the menu
 * is approved or its deadline has passed, every change is 409 `menu_locked`.
 *
 * Every route checks, in order: the event is the client's (404), the menu
 * module is on for it (403 `module_off`); then the use case checks released,
 * the version and the lock.
 */
class PortalMenuController extends Controller
{
    use ReadsMenuInput;

    public function __construct(
        private PortalEvents $events,
        private EventMenus $menus,
        private EventMenuView $view,
        private ChangeEventMenuUseCase $change,
    ) {}

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->respond($this->booking($request, $id));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $booking = $this->booking($request, $id);

        $data = $request->validate($this->selectionRules());
        $this->change->save($booking, $data, (int) $data['base_version'], byClient: true);

        return $this->respond($booking);
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        $booking = $this->booking($request, $id);

        $data = $request->validate(['base_version' => ['required', 'integer', 'min:0']]);
        $this->change->submit($booking, (int) $data['base_version']);

        return $this->respond($booking);
    }

    public function dishes(Request $request, string $id, string $guestId): JsonResponse
    {
        $booking = $this->booking($request, $id);
        $guest = $this->events->findGuest($this->client($request), $guestId);

        if ((string) $guest->plan->booking_id !== (string) $booking->id) {
            throw (new ModelNotFoundException)->setModel(\App\Models\EventGuest::class, [$guestId]);
        }

        $this->change->setDishes($booking, $guest, $this->dishesInput($request), byClient: true);

        return $this->respond($booking);
    }

    private function booking(Request $request, string $id): ResourceBooking
    {
        $booking = $this->events->find($this->client($request), $id);
        $this->events->assertModule($booking, 'menu');

        return $booking;
    }

    private function respond(ResourceBooking $booking): JsonResponse
    {
        $booking = $booking->fresh(['resource', 'plan', 'deal.pipeline']);
        $menu = $this->menus->read($booking);
        $editable = $booking->effectiveState() !== ResourceBooking::RELEASED && ! $this->menus->lockedForClient($booking, $menu);

        return response()->json($this->view->view($booking, $editable));
    }

    private function client(Request $request): PortalClient
    {
        return $request->attributes->get(PortalClient::class);
    }
}
