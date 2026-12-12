<?php

namespace App\Application\Menus;

use App\Application\Portal\PortalModules;
use App\Models\EventMenu;
use App\Models\EventMenuChoice;
use App\Models\Menu;
use App\Models\ResourceBooking;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * One event's menu row and what follows from it (root docs/30 §4.2–§4.4):
 * the deadline, the client's lock, the menus on offer, the selection.
 *
 * A read never writes: an event nobody has saved a menu for reads as an
 * unsaved draft at version 0, and the row is created by the first save
 * (under a lock, see forWrite()). A screen being looked at leaves no trace
 * in the audit log.
 */
class EventMenus
{
    public function read(ResourceBooking $booking): EventMenu
    {
        return EventMenu::query()->with('choices')->where('booking_id', $booking->id)->first()
            ?? $this->blank($booking);
    }

    /**
     * The row, created if needed, locked until the transaction ends: two
     * saves of one menu run one after the other, and the second sees the
     * first's version. Call inside DB::transaction().
     */
    public function forWrite(ResourceBooking $booking): EventMenu
    {
        $menu = EventMenu::query()->firstOrCreate(
            ['booking_id' => $booking->id],
            ['state' => EventMenu::DRAFT, 'version' => 0],
        );

        return EventMenu::query()->with('choices')->whereKey($menu->id)->lockForUpdate()->firstOrFail();
    }

    /** The stated deadline, else the event's start minus the pipeline's (or event's) `menu_close_days`. */
    public function closesAt(ResourceBooking $booking, EventMenu $menu): CarbonInterface
    {
        return $menu->closes_at
            ?? $booking->starts_at->copy()->subDays(PortalModules::for($booking)->menuCloseDays);
    }

    /** Approved, or past the deadline: only staff change it now (§4.4). */
    public function lockedForClient(ResourceBooking $booking, EventMenu $menu): bool
    {
        return $menu->state === EventMenu::APPROVED || now()->greaterThanOrEqualTo($this->closesAt($booking, $menu));
    }

    /**
     * The menus this event may choose from: active ones, limited to the
     * event's list when it has one, with their groups and options loaded.
     *
     * @return Collection<int, Menu>
     */
    public function offered(EventMenu $menu): Collection
    {
        return Menu::query()
            ->with('groups.options.photos')
            ->where('is_active', true)
            ->when(is_array($menu->offered_menu_ids), fn ($q) => $q->whereIn('id', $menu->offered_menu_ids ?: ['']))
            ->orderBy('position')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * What the view lists: the offer, plus a chosen menu that has since
     * been retired or taken out of it — a selection always reads.
     *
     * @return Collection<int, Menu>
     */
    public function forView(EventMenu $menu): Collection
    {
        $menus = $this->offered($menu);
        $missing = array_diff(array_filter([$menu->menu_id, $menu->child_menu_id]), $menus->modelKeys());

        if ($missing !== []) {
            $menus = $menus->concat(Menu::query()->with('groups.options.photos')->whereIn('id', $missing)->get());
        }

        return $menus->values();
    }

    /**
     * The stored selection: the chosen menus and, per group, the options
     * picked (MenuServing puts them in the menu's order).
     *
     * @return array{menu_id: ?string, child_menu_id: ?string, options: array<string, array<int, string>>}
     */
    public function selection(EventMenu $menu): array
    {
        $options = [];

        foreach ($menu->choices as $choice) {
            /** @var EventMenuChoice $choice */
            $options[(string) $choice->group_id][] = (string) $choice->option_id;
        }

        return [
            'menu_id' => $menu->menu_id === null ? null : (string) $menu->menu_id,
            'child_menu_id' => $menu->child_menu_id === null ? null : (string) $menu->child_menu_id,
            'options' => $options,
        ];
    }

    private function blank(ResourceBooking $booking): EventMenu
    {
        $menu = new EventMenu(['booking_id' => $booking->id, 'state' => EventMenu::DRAFT, 'version' => 0]);
        $menu->setRelation('choices', new Collection);

        return $menu;
    }
}
