<?php

namespace App\Application\UseCases\Menus;

use App\Application\Events\EventAccess;
use App\Application\Menus\EventMenus;
use App\Application\Menus\MenuSelectionRules;
use App\Application\Menus\MenuServing;
use App\Application\Services\TenantLocales;
use App\Domain\Exceptions\EventConflictException;
use App\Domain\Exceptions\MenuIncompleteException;
use App\Models\Admin;
use App\Models\EventGuest;
use App\Models\EventGuestChoice;
use App\Models\EventMenu;
use App\Models\EventMenuChoice;
use App\Models\Menu;
use App\Models\ResourceBooking;
use App\Notifications\MenuSubmittedNotification;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Every change to an event's menu (root docs/30 §4.3–§4.5), by the client
 * or by staff.
 *
 * Each runs in one transaction on the event menu's row, locked, and checks
 * in this order: the event is not released (409 `released`), the version
 * the writer read is the current one (409 `version_conflict`), and — for
 * the client only — the menu is not locked (409 `menu_locked`). Staff are
 * never locked out. Every write to the row raises its version; a guest's
 * dish does not, since it is not the row.
 */
class ChangeEventMenuUseCase
{
    public function __construct(
        private EventMenus $menus,
        private MenuSelectionRules $rules,
        private MenuServing $serving,
        private EventAccess $access,
        private TenantLocales $locales,
    ) {}

    /**
     * Saves the selection as it is (a draft may be incomplete, never
     * invalid). A client changing a submitted menu takes it back to draft;
     * staff leave the state where it is.
     *
     * @param  array{menu_id?: ?string, child_menu_id?: ?string, options?: array<string, array<int, string>>}  $input
     */
    public function save(ResourceBooking $booking, array $input, int $baseVersion, bool $byClient): EventMenu
    {
        return DB::transaction(function () use ($booking, $input, $baseVersion, $byClient) {
            $menu = $this->open($booking, $baseVersion, $byClient);
            $selection = $this->normalise($input);

            $errors = $this->rules->invalid($selection, $this->menus->offered($menu));

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $menu->menu_id = $selection['menu_id'];
            $menu->child_menu_id = $selection['child_menu_id'];

            if ($byClient && $menu->state === EventMenu::SUBMITTED) {
                $menu->state = EventMenu::DRAFT;
                $menu->submitted_at = null;
            }

            $this->replaceChoices($menu, $selection);
            $this->bump($menu);
            $this->dropStaleDishes($booking, $menu);

            return $menu;
        });
    }

    /** The client sends a complete menu to the business, which is told. */
    public function submit(ResourceBooking $booking, int $baseVersion): EventMenu
    {
        $menu = DB::transaction(function () use ($booking, $baseVersion) {
            $menu = $this->open($booking, $baseVersion, byClient: true);
            $this->assertComplete($menu);

            $menu->state = EventMenu::SUBMITTED;
            $menu->submitted_at = now();
            $this->bump($menu);

            return $menu;
        });

        $this->notifySubmitted($booking);

        return $menu;
    }

    /** Staff accept it — from a submitted menu, or straight from a draft agreed by phone. */
    public function approve(ResourceBooking $booking, int $baseVersion, Admin $admin): EventMenu
    {
        return DB::transaction(function () use ($booking, $baseVersion, $admin) {
            $menu = $this->open($booking, $baseVersion, byClient: false);
            $this->assertComplete($menu);

            $menu->state = EventMenu::APPROVED;
            $menu->approved_at = now();
            $menu->approved_by_admin_id = (string) $admin->id;
            $this->bump($menu);

            return $menu;
        });
    }

    /** Staff give it back to the client, as a draft. */
    public function reopen(ResourceBooking $booking, int $baseVersion): EventMenu
    {
        return DB::transaction(function () use ($booking, $baseVersion) {
            $menu = $this->open($booking, $baseVersion, byClient: false);

            $menu->state = EventMenu::DRAFT;
            $menu->submitted_at = null;
            $menu->approved_at = null;
            $menu->approved_by_admin_id = null;
            $this->bump($menu);

            return $menu;
        });
    }

    /**
     * Which menus are offered, and until when the client may choose. Only
     * the keys given change. Taking a chosen menu out of the offer is
     * refused: the selection would stop reading as a valid one.
     *
     * @param  array{offered_menu_ids?: ?array<int, string>, closes_at?: ?CarbonInterface}  $settings
     */
    public function settings(ResourceBooking $booking, array $settings): EventMenu
    {
        return DB::transaction(function () use ($booking, $settings) {
            $this->access->assertOpen($booking);
            $menu = $this->menus->forWrite($booking);

            if (array_key_exists('offered_menu_ids', $settings)) {
                $offered = $settings['offered_menu_ids'] === null ? null : array_values(array_unique($settings['offered_menu_ids']));

                foreach (array_filter([$menu->menu_id, $menu->child_menu_id]) as $chosen) {
                    if ($offered !== null && ! in_array((string) $chosen, $offered, true)) {
                        throw ValidationException::withMessages(['offered_menu_ids' => __('menus.validation.chosen_not_offered')]);
                    }
                }

                $menu->offered_menu_ids = $offered;
            }

            if (array_key_exists('closes_at', $settings)) {
                $menu->closes_at = $settings['closes_at'];
            }

            $this->bump($menu);

            return $menu;
        });
    }

    /**
     * A guest's dish in `per_guest` groups: an option picked for that group
     * in the guest's own menu, or null to go back to the suggestion.
     *
     * @param  array<string, ?string>  $dishes  group id → option id | null
     */
    public function setDishes(ResourceBooking $booking, EventGuest $guest, array $dishes, bool $byClient): void
    {
        DB::transaction(function () use ($booking, $guest, $dishes, $byClient) {
            $this->access->assertOpen($booking);
            $menu = $this->menus->forWrite($booking);

            if ($byClient && $this->menus->lockedForClient($booking, $menu)) {
                throw new EventConflictException(__('menus.errors.menu_locked'), 'menu_locked');
            }

            $selection = $this->menus->selection($menu);
            $chosen = Menu::query()->with('groups.options')
                ->whereIn('id', array_filter([$selection['menu_id'], $selection['child_menu_id']]))
                ->get()
                ->keyBy(fn (Menu $m) => (string) $m->id);
            $isChild = in_array('child', $guest->tags ?? [], true);
            $guestMenu = $chosen->get($isChild && $selection['child_menu_id'] !== null ? $selection['child_menu_id'] : (string) $selection['menu_id']);
            $picked = $guestMenu === null ? [] : $this->serving->picked($selection, [$guestMenu]);
            $groups = $guestMenu?->groups->keyBy(fn ($g) => (string) $g->id);

            $errors = [];

            foreach ($dishes as $groupId => $optionId) {
                $group = $groups?->get((string) $groupId);

                if ($group === null || ! $group->is_active || ! $group->per_guest) {
                    $errors[(string) $groupId] = __('menus.validation.not_a_guest_choice');
                } elseif ($optionId !== null && ! in_array($optionId, array_map(fn ($o) => (string) $o->id, $picked[(string) $groupId] ?? []), true)) {
                    $errors[(string) $groupId] = __('menus.validation.dish_not_picked');
                }
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            foreach ($dishes as $groupId => $optionId) {
                $query = EventGuestChoice::query()->where('guest_id', $guest->id)->where('group_id', $groupId);

                $optionId === null
                    ? $query->delete()
                    : EventGuestChoice::query()->updateOrCreate(
                        ['guest_id' => $guest->id, 'group_id' => $groupId],
                        ['option_id' => $optionId],
                    );
            }
        });
    }

    /** The row, locked, after the checks every write makes (see the class doc). */
    private function open(ResourceBooking $booking, int $baseVersion, bool $byClient): EventMenu
    {
        $this->access->assertOpen($booking);
        $menu = $this->menus->forWrite($booking);

        if ($baseVersion !== (int) $menu->version) {
            throw new EventConflictException(__('menus.errors.version_conflict'), 'version_conflict', [
                'version' => (int) $menu->version,
                'updated_at' => $menu->updated_at?->toIso8601String(),
            ]);
        }

        if ($byClient && $this->menus->lockedForClient($booking, $menu)) {
            throw new EventConflictException(__('menus.errors.menu_locked'), 'menu_locked');
        }

        return $menu;
    }

    private function assertComplete(EventMenu $menu): void
    {
        $missing = $this->rules->missing($this->menus->selection($menu), $this->menus->offered($menu));

        if ($missing !== []) {
            throw new MenuIncompleteException($missing);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{menu_id: ?string, child_menu_id: ?string, options: array<string, array<int, string>>}
     */
    private function normalise(array $input): array
    {
        $options = [];

        foreach ((array) ($input['options'] ?? []) as $groupId => $ids) {
            $ids = array_values(array_unique(array_map('strval', (array) $ids)));

            if ($ids !== []) {
                $options[(string) $groupId] = $ids;
            }
        }

        return [
            'menu_id' => isset($input['menu_id']) ? (string) $input['menu_id'] : null,
            'child_menu_id' => isset($input['child_menu_id']) ? (string) $input['child_menu_id'] : null,
            'options' => $options,
        ];
    }

    /** @param array{options: array<string, array<int, string>>} $selection */
    private function replaceChoices(EventMenu $menu, array $selection): void
    {
        // Not audited row by row: the event menu's own row and version say
        // the selection changed.
        EventMenuChoice::query()->where('event_menu_id', $menu->id)->delete();

        foreach ($selection['options'] as $groupId => $optionIds) {
            foreach ($optionIds as $optionId) {
                EventMenuChoice::query()->create(['event_menu_id' => $menu->id, 'group_id' => $groupId, 'option_id' => $optionId]);
            }
        }

        $menu->setRelation('choices', EventMenuChoice::query()->where('event_menu_id', $menu->id)->get());
    }

    /**
     * A guest's dish that is no longer picked was already being ignored (the
     * suggestion applies); the save is where it goes for good (§4.5).
     */
    private function dropStaleDishes(ResourceBooking $booking, EventMenu $menu): void
    {
        $guestIds = $booking->plan?->guests()->pluck('id')->all() ?? [];

        if ($guestIds === []) {
            return;
        }

        $selection = $this->menus->selection($menu);
        $perGuest = Menu::query()->with('groups')
            ->whereIn('id', array_filter([$selection['menu_id'], $selection['child_menu_id']]))
            ->get()
            ->flatMap(fn (Menu $m) => $m->groups->where('per_guest', true)->where('is_active', true)->all())
            ->map(fn ($g) => (string) $g->id)
            ->all();

        $stale = EventGuestChoice::query()->whereIn('guest_id', $guestIds)->get()
            ->reject(fn (EventGuestChoice $c) => in_array((string) $c->group_id, $perGuest, true)
                && in_array((string) $c->option_id, $selection['options'][(string) $c->group_id] ?? [], true));

        if ($stale->isNotEmpty()) {
            EventGuestChoice::query()->whereIn('id', $stale->modelKeys())->delete();
        }
    }

    private function bump(EventMenu $menu): void
    {
        $menu->version = (int) $menu->version + 1;
        $menu->save();
    }

    /**
     * The deal's owner — or, with nobody responsible, the tenant owner — is
     * told in their own language. Best effort, after the commit: a failed
     * notification never undoes a submitted menu.
     */
    private function notifySubmitted(ResourceBooking $booking): void
    {
        try {
            $deal = $booking->deal;
            $admin = ($deal?->assigned_admin_id === null ? null : Admin::query()->where('is_active', true)->find($deal->assigned_admin_id))
                ?? Admin::query()->where('is_tenant_owner', true)->first();

            if ($admin === null) {
                return;
            }

            $locale = is_string($admin->locale) && $admin->locale !== '' ? $admin->locale : $this->locales->default();

            $admin->notify((new MenuSubmittedNotification(
                (string) $booking->id,
                (string) ($booking->title ?? $deal?->title ?? ''),
                (string) ($deal?->contact?->name ?? ''),
                $booking->starts_at->toDateString(),
            ))->locale($locale));
        } catch (\Throwable $e) {
            Log::warning('Menu submitted notification failed', ['booking_id' => (string) $booking->id, 'error' => $e->getMessage()]);
        }
    }
}
