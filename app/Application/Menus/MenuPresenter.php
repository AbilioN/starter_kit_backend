<?php

namespace App\Application\Menus;

use App\Application\Services\TranslatedText;
use App\Models\Menu;
use App\Models\MenuGroup;
use App\Models\MenuOption;
use App\Models\MenuOptionPhoto;

/**
 * How a menu reads (root docs/30 §4.7, §4.8; docs/31 §2.2, §3), in the admin
 * catalogue and in an event's menu view alike. Prices are strings, as
 * `extras_total` is; photos are public URLs, since clients see them.
 *
 * `name` and `description` are always resolved in the reader's language
 * (TranslatedText). Staff also get the maps they edit, `names` and
 * `descriptions`; the portal's shape is unchanged.
 */
class MenuPresenter
{
    public function __construct(
        private MenuPhotoStore $photos,
        private TranslatedText $text,
    ) {}

    /**
     * Expects `groups.options.photos` loaded.
     *
     * @param  callable(MenuGroup): bool|null  $keepGroup  which groups to show (default: every one loaded)
     * @param  callable(MenuOption): bool|null  $keepOption  which options to show (default: every one loaded)
     * @return array<string, mixed>
     */
    public function menu(Menu $menu, ?callable $keepGroup = null, ?callable $keepOption = null, bool $withTranslations = false): array
    {
        return [
            'id' => (string) $menu->id,
            ...$this->text('name', $menu->names, $withTranslations),
            ...$this->text('description', $menu->descriptions, $withTranslations),
            'photo_url' => $this->photoUrl($menu),
            'price_per_person' => $menu->price_per_person === null ? null : (string) $menu->price_per_person,
            'for_children' => (bool) $menu->for_children,
            'is_active' => (bool) $menu->is_active,
            'position' => (int) $menu->position,
            'groups' => $menu->groups
                ->filter(fn (MenuGroup $g) => $keepGroup === null || $keepGroup($g))
                ->map(fn (MenuGroup $g) => [
                    'id' => (string) $g->id,
                    ...$this->text('name', $g->names, $withTranslations),
                    'min_choices' => (int) $g->min_choices,
                    'max_choices' => (int) $g->max_choices,
                    'per_guest' => (bool) $g->per_guest,
                    'is_active' => (bool) $g->is_active,
                    'position' => (int) $g->position,
                    'options' => $g->options
                        ->filter(fn (MenuOption $o) => $keepOption === null || $keepOption($o))
                        ->map(fn (MenuOption $o) => $this->option($o, $withTranslations))
                        ->values()
                        ->all(),
                ])
                ->values()
                ->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function option(MenuOption $option, bool $withTranslations = false): array
    {
        return [
            'id' => (string) $option->id,
            ...$this->text('name', $option->names, $withTranslations),
            ...$this->text('description', $option->descriptions, $withTranslations),
            'tags' => array_values($option->tags ?? []),
            'allergens' => array_values($option->allergens ?? []),
            'extra_price' => $option->extra_price === null ? null : (string) $option->extra_price,
            'photos' => $option->photos->map(fn (MenuOptionPhoto $p) => $this->photo($p, withPosition: false))->values()->all(),
            'is_active' => (bool) $option->is_active,
            'position' => (int) $option->position,
        ];
    }

    /** @return array<string, mixed> */
    public function photo(MenuOptionPhoto $photo, bool $withPosition = true): array
    {
        return [
            'id' => (string) $photo->id,
            'url' => $this->photos->url($photo->path),
            ...($withPosition ? ['position' => (int) $photo->position] : []),
        ];
    }

    public function photoUrl(Menu $menu): ?string
    {
        return $this->photos->url($menu->photo_path);
    }

    /** A dish's or a menu's name in the reader's language. */
    public function name(Menu|MenuGroup|MenuOption $model): ?string
    {
        return $this->text->resolve($model->names);
    }

    /**
     * `name` (resolved), and for staff `names` (the map) beside it.
     *
     * @return array<string, mixed>
     */
    private function text(string $key, mixed $map, bool $withTranslations): array
    {
        $resolved = [$key => $this->text->resolve($map)];

        return $withTranslations ? $resolved + [$key.'s' => (object) TranslatedText::clean($map)] : $resolved;
    }
}
