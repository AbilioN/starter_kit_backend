<?php

namespace App\Application\Portal;

use App\Models\Pipeline;
use App\Models\ResourceBooking;

/**
 * Which portal functions a client gets for one event (root docs/30 §3), in
 * the one place they are computed — never in a controller.
 *
 * The product's defaults ← the deal's pipeline (`pipelines.portal_modules`)
 * ← this event's override (`resource_bookings.portal_modules`): a key
 * present at a later level wins. Seating needs the guest list, so it is off
 * whenever guests are.
 */
final class PortalModules
{
    /** What a pipeline without a setting gives: what docs/29 built. */
    public const DEFAULTS = ['guests' => true, 'seating' => true, 'menu' => false, 'menu_close_days' => 30];

    /** The keys a setting may carry. */
    public const KEYS = ['guests', 'seating', 'menu', 'menu_close_days'];

    public const MAX_CLOSE_DAYS = 365;

    public function __construct(
        public readonly bool $guests,
        public readonly bool $seating,
        public readonly bool $menu,
        public readonly int $menuCloseDays,
    ) {}

    public static function for(ResourceBooking $booking): self
    {
        $settings = array_replace(
            self::ofPipeline($booking->deal?->pipeline),
            self::clean($booking->portal_modules),
        );

        return new self(
            guests: (bool) $settings['guests'],
            seating: (bool) $settings['guests'] && (bool) $settings['seating'],
            menu: (bool) $settings['menu'],
            menuCloseDays: (int) $settings['menu_close_days'],
        );
    }

    /**
     * A pipeline's settings with every key filled in: what its events get
     * when they do not override anything.
     *
     * @return array{guests: bool, seating: bool, menu: bool, menu_close_days: int}
     */
    public static function ofPipeline(?Pipeline $pipeline): array
    {
        return array_replace(self::DEFAULTS, self::clean($pipeline?->portal_modules));
    }

    /**
     * Only the known keys, with their types — whatever a stored or sent
     * object holds.
     *
     * @return array<string, bool|int>
     */
    public static function clean(mixed $settings): array
    {
        if (! is_array($settings)) {
            return [];
        }

        $clean = [];

        foreach (['guests', 'seating', 'menu'] as $key) {
            if (array_key_exists($key, $settings) && $settings[$key] !== null) {
                $clean[$key] = (bool) $settings[$key];
            }
        }

        if (isset($settings['menu_close_days']) && is_numeric($settings['menu_close_days'])) {
            $clean['menu_close_days'] = max(0, min(self::MAX_CLOSE_DAYS, (int) $settings['menu_close_days']));
        }

        return $clean;
    }

    /** The validation rules for a settings object under `$prefix`. */
    public static function rules(string $prefix): array
    {
        return [
            "{$prefix}guests" => ['sometimes', 'boolean'],
            "{$prefix}seating" => ['sometimes', 'boolean'],
            "{$prefix}menu" => ['sometimes', 'boolean'],
            "{$prefix}menu_close_days" => ['sometimes', 'integer', 'min:0', 'max:'.self::MAX_CLOSE_DAYS],
        ];
    }

    /** @return array{guests: bool, seating: bool, menu: bool, menu_close_days: int} */
    public function toArray(): array
    {
        return [
            'guests' => $this->guests,
            'seating' => $this->seating,
            'menu' => $this->menu,
            'menu_close_days' => $this->menuCloseDays,
        ];
    }
}
