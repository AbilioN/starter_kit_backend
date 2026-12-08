<?php

namespace App\Application\FilterPresets;

use App\Application\CustomFields\FieldViewer;
use App\Application\UseCases\CustomField\FilterByCustomFieldsUseCase;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The screens a filter can be saved on, and what each may hold.
 *
 * An explicit list, like the action and tool registries: a screen becomes
 * savable by a line someone reviewed, never by a client sending a new name.
 *
 * ## The same validation as a filter typed by hand
 *
 * A preset is checked against the rules the screen's own endpoint applies,
 * with the tenant's fields run through FilterByCustomFieldsUseCase for the
 * person SAVING it — so nobody can save a filter on a field they could not
 * filter on. Applying it runs the query again, for the person APPLYING it,
 * under their own row and column rules: a shared preset never shows anyone
 * more than they could have asked for themselves.
 */
final class FilterPresetScreens
{
    /** @var array<string, array{read_permission: string, host: string}> */
    private const SCREENS = [
        'agenda' => ['read_permission' => 'appointment-read', 'host' => 'appointments'],
    ];

    public function __construct(private FilterByCustomFieldsUseCase $customFilters) {}

    /** @return array<int, string> */
    public function keys(): array
    {
        return array_keys(self::SCREENS);
    }

    public function readPermission(string $screen): string
    {
        return self::SCREENS[$screen]['read_permission']
            ?? throw new \InvalidArgumentException("Unknown filter screen [{$screen}].");
    }

    /**
     * Validates a preset's filters for one screen and returns them tidied:
     * empty values dropped, so "do not narrow by this" is stored as absence.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function normalize(string $screen, array $filters, FieldViewer $viewer): array
    {
        $rules = $this->rules($screen);

        $unknown = array_diff(array_keys($filters), array_keys($rules), ['custom']);

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'filters' => [trans('validation.custom.unknown_preset_filter', ['keys' => implode(', ', $unknown)])],
            ]);
        }

        $validated = Validator::make($filters, $rules)->validate();

        $custom = array_filter(
            (array) ($filters['custom'] ?? []),
            fn ($v) => $v !== null && $v !== '' && $v !== [],
        );

        // Refuses a field this person may not see or filter on, with the
        // same message as an invented one — the oracle rule.
        $this->customFilters->parse(self::SCREENS[$screen]['host'], $custom, $viewer);

        if (isset($validated['q'])) {
            $validated['q'] = trim((string) $validated['q']);
        }

        if (isset($validated['assigned_admin_ids'])) {
            $validated['assigned_admin_ids'] = array_values(array_unique($validated['assigned_admin_ids']));
        }

        $tidy = array_filter($validated, fn ($v) => $v !== null && $v !== '' && $v !== []);

        if ($custom !== []) {
            $tidy['custom'] = $custom;
        }

        ksort($tidy);

        return $tidy;
    }

    /**
     * Whether this reader could apply the preset as saved.
     *
     * A shared preset can name a tenant field the reader is not allowed to
     * see. Offered anyway, it would print the hidden value in its own
     * parameters ("Contract number: 4471…") — so it is not offered.
     *
     * @param  array<string, mixed>  $filters
     */
    public function applicableBy(string $screen, array $filters, FieldViewer $viewer): bool
    {
        try {
            $this->customFilters->parse(self::SCREENS[$screen]['host'], (array) ($filters['custom'] ?? []), $viewer);
        } catch (ValidationException) {
            return false;
        }

        return true;
    }

    /** @return array<string, array<int, string>> */
    private function rules(string $screen): array
    {
        return match ($screen) {
            // Mirrors AgendaController::index(). `me` in assigned_admin_ids is
            // resolved there, per reader, which is what makes one shared
            // "Mine" button mean something different to each person.
            'agenda' => [
                'type_id' => ['nullable', 'string', 'max:36'],
                'status_id' => ['nullable', 'string', 'max:36'],
                'assigned_admin_ids' => ['nullable', 'array', 'max:100'],
                'assigned_admin_ids.*' => ['string', 'max:36'],
                'q' => ['nullable', 'string', 'max:100'],
                'view' => ['nullable', 'in:day,week,month'],
                'group_by' => ['nullable', 'in:assigned_admin,type,status,city'],
            ],
            default => throw new \InvalidArgumentException("Unknown filter screen [{$screen}]."),
        };
    }
}
