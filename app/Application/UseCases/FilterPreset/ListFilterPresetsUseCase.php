<?php

namespace App\Application\UseCases\FilterPreset;

use App\Application\CustomFields\FieldViewer;
use App\Application\FilterPresets\FilterPresetScreens;
use App\Models\FilterPreset;

/**
 * The saved filters one admin sees on one screen: everything published, then
 * their own (CRM roadmap 2.2).
 */
class ListFilterPresetsUseCase
{
    public function __construct(private FilterPresetScreens $screens) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function execute(string $screen, string $adminId, FieldViewer $viewer, bool $canManageShared): array
    {
        return FilterPreset::query()
            ->where('screen', $screen)
            ->where(fn ($q) => $q->where('is_shared', true)->orWhere('created_by_admin_id', $adminId))
            // Published first: they are the team's vocabulary, the personal
            // ones are a person's shortcuts.
            ->orderByDesc('is_shared')
            ->orderBy('name')
            ->get()
            // A published preset naming a field this reader may not see would
            // print that field's value in its own parameters, so it is left
            // out — not shown disabled, which would still show the value.
            ->filter(fn (FilterPreset $p) => $this->screens->applicableBy($screen, $p->filters ?? [], $viewer))
            ->map(fn (FilterPreset $p) => self::present($p, $adminId, $canManageShared))
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    public static function present(FilterPreset $preset, string $adminId, bool $canManageShared): array
    {
        $mine = $preset->created_by_admin_id === $adminId;

        return [
            'id' => $preset->id,
            'screen' => $preset->screen,
            'name' => $preset->name,
            'filters' => (object) ($preset->filters ?? []),
            'is_shared' => $preset->is_shared,
            'mine' => $mine,
            // Decided here so the panel never offers an edit the server
            // refuses: a published preset is the team's, and changing it is
            // the publishing permission's business, whoever saved it.
            'can_edit' => $preset->is_shared ? $canManageShared : $mine,
        ];
    }
}
