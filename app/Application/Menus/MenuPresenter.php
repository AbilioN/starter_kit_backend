<?php

namespace App\Application\Menus;

use App\Application\Platform\ConnectedTenant;
use App\Application\Platform\PlatformUrls;
use App\Models\Menu;
use App\Models\MenuGroup;
use App\Models\MenuOption;

/**
 * How a menu reads (root docs/30 §4.7, §4.8), in the admin catalogue and in
 * an event's menu view alike. Prices are strings, as `extras_total` is; the
 * photo is a public URL, since clients see it.
 */
class MenuPresenter
{
    private ?string $subdomain = null;

    public function __construct(
        private PlatformUrls $urls,
        private ConnectedTenant $tenant,
    ) {}

    /**
     * @param  callable(MenuGroup): bool|null  $keepGroup  which groups to show (default: every one loaded)
     * @param  callable(MenuOption): bool|null  $keepOption  which options to show (default: every one loaded)
     * @return array<string, mixed>
     */
    public function menu(Menu $menu, ?callable $keepGroup = null, ?callable $keepOption = null): array
    {
        return [
            'id' => (string) $menu->id,
            'name' => $menu->name,
            'description' => $menu->description,
            'photo_url' => $this->photoUrl($menu),
            'price_per_person' => $menu->price_per_person === null ? null : (string) $menu->price_per_person,
            'for_children' => (bool) $menu->for_children,
            'is_active' => (bool) $menu->is_active,
            'position' => (int) $menu->position,
            'groups' => $menu->groups
                ->filter(fn (MenuGroup $g) => $keepGroup === null || $keepGroup($g))
                ->map(fn (MenuGroup $g) => [
                    'id' => (string) $g->id,
                    'name' => $g->name,
                    'min_choices' => (int) $g->min_choices,
                    'max_choices' => (int) $g->max_choices,
                    'per_guest' => (bool) $g->per_guest,
                    'is_active' => (bool) $g->is_active,
                    'position' => (int) $g->position,
                    'options' => $g->options
                        ->filter(fn (MenuOption $o) => $keepOption === null || $keepOption($o))
                        ->map(fn (MenuOption $o) => $this->option($o))
                        ->values()
                        ->all(),
                ])
                ->values()
                ->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function option(MenuOption $option): array
    {
        return [
            'id' => (string) $option->id,
            'name' => $option->name,
            'description' => $option->description,
            'tags' => array_values($option->tags ?? []),
            'allergens' => array_values($option->allergens ?? []),
            'extra_price' => $option->extra_price === null ? null : (string) $option->extra_price,
            'is_active' => (bool) $option->is_active,
            'position' => (int) $option->position,
        ];
    }

    public function photoUrl(Menu $menu): ?string
    {
        if ($menu->photo_path === null || $menu->photo_path === '') {
            return null;
        }

        $this->subdomain ??= (string) $this->tenant->get()?->subdomain;

        return $this->urls->publicFile($menu->photo_path, $this->subdomain);
    }
}
