<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The bodies of an event's menu writes (root docs/30 §4.6, §4.7), read the
 * same way by the portal and by the panel.
 */
trait ReadsMenuInput
{
    /** `{ base_version, menu_id, child_menu_id?, options: { "<group_id>": ["<option_id>", …] } }` */
    protected function selectionRules(): array
    {
        return [
            'base_version' => ['required', 'integer', 'min:0'],
            'menu_id' => ['present', 'nullable', 'string', 'max:36'],
            'child_menu_id' => ['sometimes', 'nullable', 'string', 'max:36'],
            'options' => ['sometimes', 'array', 'max:60'],
            'options.*' => ['array', 'max:100'],
            'options.*.*' => ['string', 'max:36'],
        ];
    }

    /**
     * `{ "<group_id>": "<option_id>" | null }`
     *
     * @return array<string, ?string>
     */
    protected function dishesInput(Request $request): array
    {
        $dishes = $request->json()->all();
        $wellFormed = is_array($dishes) && $dishes !== [] && count($dishes) <= 60;

        foreach ($wellFormed ? $dishes : [] as $groupId => $optionId) {
            $wellFormed = $wellFormed
                && is_string($groupId) && mb_strlen($groupId) <= 36
                && ($optionId === null || (is_string($optionId) && mb_strlen($optionId) <= 36));
        }

        if (! $wellFormed) {
            throw ValidationException::withMessages(['dishes' => __('menus.validation.dishes_shape')]);
        }

        return $dishes;
    }
}
