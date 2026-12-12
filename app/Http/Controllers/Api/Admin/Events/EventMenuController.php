<?php

namespace App\Http\Controllers\Api\Admin\Events;

use App\Application\Events\EventAccess;
use App\Application\Menus\EventMenuView;
use App\Application\UseCases\Menus\ChangeEventMenuUseCase;
use App\Http\Controllers\Concerns\ReadsMenuInput;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\EventGuest;
use App\Models\ResourceBooking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * An event's menu, as staff work it (root docs/30 §4.7): the same view and
 * rules as the client's, never locked by the deadline or the approval, plus
 * the offer, the deadline, approving, reopening and the kitchen sheet.
 *
 * Who may do what is the event's (EventAccess): seeing it to read the menu,
 * editing it to change it — and to read the kitchen sheet, which carries
 * the guests' allergy notes.
 */
class EventMenuController extends Controller
{
    use ReadsMenuInput;

    public function __construct(
        private EventAccess $access,
        private EventMenuView $view,
        private ChangeEventMenuUseCase $menus,
    ) {}

    public function show(Request $request, string $id): JsonResponse
    {
        $booking = $this->find($id);
        $this->access->assertView($this->admin($request), $booking);

        return $this->respond($request, $booking);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $booking = $this->editable($request, $id);

        $data = $request->validate($this->selectionRules());
        $this->menus->save($booking, $data, (int) $data['base_version'], byClient: false);

        return $this->respond($request, $booking);
    }

    public function dishes(Request $request, string $id, string $guestId): JsonResponse
    {
        $booking = $this->editable($request, $id);
        $guest = EventGuest::query()->whereKey($guestId)->where('event_plan_id', $booking->plan?->id)->firstOrFail();

        $this->menus->setDishes($booking, $guest, $this->dishesInput($request), byClient: false);

        return $this->respond($request, $booking);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $booking = $this->editable($request, $id);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:0']]);

        $this->menus->approve($booking, (int) $data['base_version'], $this->admin($request));

        return $this->respond($request, $booking);
    }

    public function reopen(Request $request, string $id): JsonResponse
    {
        $booking = $this->editable($request, $id);
        $data = $request->validate(['base_version' => ['required', 'integer', 'min:0']]);

        $this->menus->reopen($booking, (int) $data['base_version']);

        return $this->respond($request, $booking);
    }

    public function settings(Request $request, string $id): JsonResponse
    {
        $booking = $this->editable($request, $id);

        $data = $request->validate([
            'offered_menu_ids' => ['sometimes', 'nullable', 'array', 'max:200'],
            'offered_menu_ids.*' => ['string', 'distinct', Rule::exists('menus', 'id')->where('is_active', true)],
            'closes_at' => ['sometimes', 'nullable', 'date'],
        ]);

        $settings = [];

        if ($request->has('offered_menu_ids')) {
            $settings['offered_menu_ids'] = $data['offered_menu_ids'] ?? null;
        }

        if ($request->has('closes_at')) {
            $settings['closes_at'] = isset($data['closes_at']) ? Carbon::parse($data['closes_at']) : null;
        }

        $this->menus->settings($booking, $settings);

        return $this->respond($request, $booking);
    }

    public function sheet(Request $request, string $id): JsonResponse
    {
        $booking = $this->editable($request, $id);

        return response()->json(['success' => true, 'data' => $this->view->sheet($booking)]);
    }

    private function respond(Request $request, ResourceBooking $booking): JsonResponse
    {
        $booking = $this->find((string) $booking->id);
        $admin = $this->admin($request);
        $editable = $this->access->canEdit($admin, $booking) && $booking->effectiveState() !== ResourceBooking::RELEASED;

        return response()->json(['success' => true, 'data' => $this->view->view($booking, $editable, forStaff: true)]);
    }

    private function editable(Request $request, string $id): ResourceBooking
    {
        $booking = $this->find($id);
        $this->access->assertEdit($this->admin($request), $booking);

        return $booking;
    }

    private function find(string $id): ResourceBooking
    {
        return ResourceBooking::with(['resource', 'deal.pipeline', 'deal.contact', 'plan'])->findOrFail($id);
    }

    private function admin(Request $request): Admin
    {
        return $request->user();
    }
}
