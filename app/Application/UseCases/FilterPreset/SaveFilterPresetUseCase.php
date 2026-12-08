<?php

namespace App\Application\UseCases\FilterPreset;

use App\Application\CustomFields\FieldViewer;
use App\Application\FilterPresets\FilterPresetScreens;
use App\Domain\Exceptions\AuthorizationException;
use App\Models\FilterPreset;
use Illuminate\Validation\ValidationException;

/**
 * Creates or changes a saved filter (CRM roadmap 2.2).
 *
 * Two rules, and they are the whole of the permission model here:
 *
 *  - a personal preset belongs to whoever saved it — nobody else edits it;
 *  - a published one belongs to the team, and publishing, editing or
 *    withdrawing it needs `filter-preset-manage`, whoever saved it.
 */
class SaveFilterPresetUseCase
{
    /**
     * Per person per screen, and published per screen. Generous; it exists so
     * a script or a stuck button cannot fill the table, not to ration anyone.
     */
    public const MAX_PER_OWNER = 50;

    public const MAX_SHARED = 50;

    public function __construct(private FilterPresetScreens $screens) {}

    /**
     * @param  array<string, mixed>  $filters
     *
     * @throws AuthorizationException|ValidationException
     */
    public function create(
        string $screen,
        string $name,
        array $filters,
        bool $shared,
        string $adminId,
        FieldViewer $viewer,
        bool $canManageShared,
    ): FilterPreset {
        if ($shared && ! $canManageShared) {
            throw new AuthorizationException('Publishing a filter for everyone requires the filter-preset-manage permission.');
        }

        $this->assertRoom($screen, $shared, $adminId);

        return FilterPreset::create([
            'screen' => $screen,
            'name' => trim($name),
            'filters' => $this->screens->normalize($screen, $filters, $viewer),
            'is_shared' => $shared,
            'created_by_admin_id' => $adminId,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $filters  null leaves them as they are
     *
     * @throws AuthorizationException|ValidationException
     */
    public function update(
        FilterPreset $preset,
        ?string $name,
        ?array $filters,
        ?bool $shared,
        string $adminId,
        FieldViewer $viewer,
        bool $canManageShared,
    ): FilterPreset {
        $this->assertCanEdit($preset, $adminId, $canManageShared);

        // Publishing or withdrawing is itself a publishing act.
        if ($shared !== null && $shared !== $preset->is_shared && ! $canManageShared) {
            throw new AuthorizationException('Publishing or withdrawing a shared filter requires the filter-preset-manage permission.');
        }

        if ($shared === true && ! $preset->is_shared) {
            $this->assertRoom($preset->screen, true, $adminId);
        }

        $preset->fill(array_filter([
            'name' => $name !== null ? trim($name) : null,
            'filters' => $filters !== null ? $this->screens->normalize($preset->screen, $filters, $viewer) : null,
            'is_shared' => $shared,
        ], fn ($v) => $v !== null))->save();

        return $preset;
    }

    /** @throws AuthorizationException */
    public function delete(FilterPreset $preset, string $adminId, bool $canManageShared): void
    {
        $this->assertCanEdit($preset, $adminId, $canManageShared);

        $preset->delete();
    }

    /** @throws AuthorizationException */
    private function assertCanEdit(FilterPreset $preset, string $adminId, bool $canManageShared): void
    {
        $allowed = $preset->is_shared ? $canManageShared : $preset->created_by_admin_id === $adminId;

        if (! $allowed) {
            throw new AuthorizationException($preset->is_shared
                ? 'Changing a shared filter requires the filter-preset-manage permission.'
                : 'A personal filter can only be changed by the person who saved it.');
        }
    }

    /** @throws ValidationException */
    private function assertRoom(string $screen, bool $shared, string $adminId): void
    {
        $query = FilterPreset::query()->where('screen', $screen);

        [$count, $max] = $shared
            ? [$query->where('is_shared', true)->count(), self::MAX_SHARED]
            : [$query->where('is_shared', false)->where('created_by_admin_id', $adminId)->count(), self::MAX_PER_OWNER];

        if ($count >= $max) {
            throw ValidationException::withMessages([
                'name' => [trans('validation.custom.too_many_presets', ['max' => $max])],
            ]);
        }
    }
}
