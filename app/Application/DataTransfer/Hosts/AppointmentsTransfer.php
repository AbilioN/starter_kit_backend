<?php

namespace App\Application\DataTransfer\Hosts;

use App\Application\DataTransfer\CellParser;
use App\Application\DataTransfer\ImportContext;
use App\Application\DataTransfer\InvalidCell;
use App\Application\DataTransfer\RowOutcome;
use App\Application\DataTransfer\TransferHostInterface;
use App\Models\Admin;
use App\Models\Appointment;
use App\Models\AppointmentStatus;
use App\Models\AppointmentType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * The agenda.
 *
 * A spreadsheet names things the way people do — "Visita", "Confirmado",
 * "maria@empresa.com" — never by id, so the work here is resolving names:
 * a type and a status by their label (or slug), an assignee by e-mail or by
 * exact name. A name that matches nothing is an error on that line, never a
 * guess: an appointment filed under the wrong status is worse than one the
 * dry run refused.
 *
 * Times follow the agenda's own reading. A date with no time and no time
 * column is a whole day; a start with no end lasts the duration column, or
 * what its type usually lasts, or an hour.
 */
final class AppointmentsTransfer implements TransferHostInterface
{
    private const DEFAULT_MINUTES = 60;

    public function key(): string
    {
        return 'appointments';
    }

    public function importPermission(): string
    {
        return 'appointment-create';
    }

    public function undoPermission(): string
    {
        return 'appointment-delete';
    }

    public function exportPermission(): string
    {
        return 'appointment-read';
    }

    public function featureFlag(): ?string
    {
        return 'features.agenda';
    }

    public function importTargets(): array
    {
        return [
            ['key' => 'title', 'type' => 'text', 'required' => true],
            ['key' => 'starts_at', 'type' => 'datetime', 'required' => true],
            ['key' => 'start_time', 'type' => 'time', 'required' => false],
            ['key' => 'ends_at', 'type' => 'datetime', 'required' => false],
            ['key' => 'end_time', 'type' => 'time', 'required' => false],
            ['key' => 'duration_minutes', 'type' => 'integer', 'required' => false],
            ['key' => 'all_day', 'type' => 'boolean', 'required' => false],
            ['key' => 'type', 'type' => 'choice', 'required' => true, 'defaultable' => true],
            ['key' => 'status', 'type' => 'choice', 'required' => true, 'defaultable' => true],
            ['key' => 'assigned_to', 'type' => 'admin', 'required' => false],
            ['key' => 'description', 'type' => 'text', 'required' => false],
            ['key' => 'location_address', 'type' => 'text', 'required' => false],
            ['key' => 'location_postcode', 'type' => 'text', 'required' => false],
            ['key' => 'location_city', 'type' => 'text', 'required' => false],
            ['key' => 'location_lat', 'type' => 'decimal', 'required' => false],
            ['key' => 'location_lng', 'type' => 'decimal', 'required' => false],
        ];
    }

    public function defaultChoices(): array
    {
        return [
            'type' => AppointmentType::query()->where('is_active', true)->orderBy('label')
                ->get(['id', 'label'])->map(fn ($t) => ['id' => $t->id, 'label' => $t->label])->all(),
            'status' => AppointmentStatus::query()->where('is_active', true)->orderBy('label')
                ->get(['id', 'label'])->map(fn ($s) => ['id' => $s->id, 'label' => $s->label])->all(),
        ];
    }

    public function prepare(array $rows, ImportContext $context): void
    {
        // Retired words are not offered: a retired type exists so that old
        // appointments keep their label, not so new ones can be filed under it.
        if (! isset($context->lookups['types'])) {
            $types = AppointmentType::query()->where('is_active', true)->get(['id', 'slug', 'label', 'default_duration_minutes']);
            $context->lookups['types'] = $this->index($types);
            $context->lookups['durations'] = $types->mapWithKeys(fn ($t) => [(string) $t->id => (int) $t->default_duration_minutes])->all();
        }

        $context->lookups['statuses'] ??= $this->index(AppointmentStatus::query()->where('is_active', true)->get(['id', 'slug', 'label']));

        if (! isset($context->lookups['admins'])) {
            $byEmail = [];
            $byName = [];

            foreach (Admin::query()->where('is_active', true)->get(['id', 'name', 'email']) as $admin) {
                $byEmail[mb_strtolower((string) $admin->email)] = (string) $admin->id;
                // Two colleagues with one name make the name ambiguous; the
                // e-mail still works.
                $name = mb_strtolower(trim((string) $admin->name));
                $byName[$name] = isset($byName[$name]) ? false : (string) $admin->id;
            }

            $context->lookups['admins'] = ['email' => $byEmail, 'name' => $byName];
        }
    }

    public function evaluate(array $values, ImportContext $context): RowOutcome
    {
        $p = $context->parser;
        $errors = [];
        $attributes = [];

        $attributes['title'] = $p->text($values['title'] ?? null);

        if ($attributes['title'] === null) {
            $errors[] = $this->required('title');
        } elseif (mb_strlen($attributes['title']) > 255) {
            $errors[] = __('data-transfer.errors.too_long', ['field' => $this->label('title'), 'max' => 255]);
        }

        foreach (['description', 'location_address', 'location_city'] as $column) {
            $attributes[$column] = $p->text($values[$column] ?? null);
        }

        $attributes['location_postcode'] = $p->text($values['location_postcode'] ?? null);

        if ($attributes['location_postcode'] !== null && mb_strlen($attributes['location_postcode']) > 32) {
            $errors[] = __('data-transfer.errors.too_long', ['field' => $this->label('location_postcode'), 'max' => 32]);
        }

        foreach (['location_lat' => 90, 'location_lng' => 180] as $column => $limit) {
            $attributes[$column] = $this->parse($errors, $column, fn () => $p->decimal($values[$column] ?? null));

            if ($attributes[$column] !== null && abs((float) $attributes[$column]) > $limit) {
                $errors[] = __('data-transfer.errors.out_of_range', ['field' => $this->label($column)]);
                $attributes[$column] = null;
            }
        }

        $attributes['appointment_type_id'] = $this->resolveChoice('type', $values, $context, $errors);
        $attributes['appointment_status_id'] = $this->resolveChoice('status', $values, $context, $errors);

        // After the type: an appointment with no end lasts what its type
        // says one usually lasts, as when it is booked on the agenda.
        $typeMinutes = $context->lookups['durations'][$attributes['appointment_type_id'] ?? ''] ?? 0;
        $this->resolveTimes($values, $p, $attributes, $errors, $typeMinutes > 0 ? $typeMinutes : self::DEFAULT_MINUTES);
        $attributes['assigned_admin_id'] = $this->resolveAdmin($values, $context, $errors);

        return new RowOutcome($attributes, $errors);
    }

    public function make(array $attributes, ImportContext $context): Model
    {
        $appointment = new Appointment;
        $appointment->fill([
            ...$attributes,
            'starts_at' => $attributes['starts_at'],
            'ends_at' => $attributes['ends_at'],
            'created_by_admin_id' => $context->admin->id,
        ]);

        return $appointment;
    }

    /**
     * Soft-deleted, like a delete from the agenda — but only if untouched.
     *
     * An appointment edited, moved to another status or reassigned since the
     * import was somebody's work after the fact, and undo keeps it.
     */
    public function undo(array $recordIds, \DateTimeInterface $importedAt): array
    {
        $outcome = array_fill_keys($recordIds, 'gone');

        foreach (Appointment::query()->whereIn('id', $recordIds)->get() as $appointment) {
            $id = (string) $appointment->id;

            if ($appointment->updated_at?->greaterThan($importedAt)) {
                $outcome[$id] = 'kept';

                continue;
            }

            $appointment->delete();
            $outcome[$id] = 'removed';
        }

        return $outcome;
    }

    public function planCapacity(): ?array
    {
        return null;
    }

    public function exportColumns(): array
    {
        return [
            'title', 'starts_at', 'ends_at', 'all_day', 'type', 'status',
            'assigned_to', 'assigned_to_email', 'description',
            'location_address', 'location_postcode', 'location_city',
            'location_lat', 'location_lng', 'created_by', 'created_at', 'id',
        ];
    }

    public function exportFilterRules(): array
    {
        return [
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:filters.from'],
            'type_id' => ['sometimes', 'nullable', 'string', 'max:36'],
            'status_id' => ['sometimes', 'nullable', 'string', 'max:36'],
            'assigned_admin_ids' => ['sometimes', 'nullable', 'array', 'max:100'],
            'assigned_admin_ids.*' => ['string', 'max:36'],
        ];
    }

    public function exportQuery(array $filters, Admin $admin): Builder
    {
        $assignees = array_map(
            fn ($id) => $id === 'me' ? (string) $admin->id : $id,
            (array) ($filters['assigned_admin_ids'] ?? []),
        );

        return Appointment::query()
            ->with(['type:id,label', 'status:id,label', 'assignedAdmin:id,name,email', 'createdBy:id,name'])
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->where('starts_at', '>=', $from.' 00:00:00'))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->where('starts_at', '<=', $to.' 23:59:59'))
            ->when($filters['type_id'] ?? null, fn ($q, $id) => $q->where('appointment_type_id', $id))
            ->when($filters['status_id'] ?? null, fn ($q, $id) => $q->where('appointment_status_id', $id))
            ->when($assignees !== [], fn ($q) => $q->whereIn('assigned_admin_id', $assignees));
    }

    public function exportSortColumn(): string
    {
        return 'starts_at';
    }

    public function exportValue(Model $record, string $column, string $locale): mixed
    {
        /** @var Appointment $record */
        return match ($column) {
            'starts_at', 'ends_at' => $record->getAttribute($column)?->format($record->all_day ? 'Y-m-d' : 'Y-m-d H:i'),
            'created_at' => $record->created_at?->format('Y-m-d H:i'),
            'all_day' => (bool) $record->all_day,
            'type' => $record->type?->label,
            'status' => $record->status?->label,
            'assigned_to' => $record->assignedAdmin?->name,
            'assigned_to_email' => $record->assignedAdmin?->email,
            'created_by' => $record->createdBy?->name,
            default => $record->getAttribute($column),
        };
    }

    /**
     * starts_at / ends_at from up to six columns.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, string>  $errors
     */
    private function resolveTimes(array $values, CellParser $p, array &$attributes, array &$errors, int $defaultMinutes): void
    {
        $start = $this->parse($errors, 'starts_at', fn () => $p->dateTime($values['starts_at'] ?? null));
        $startTime = $this->parse($errors, 'start_time', fn () => $p->time($values['start_time'] ?? null));
        $end = $this->parse($errors, 'ends_at', fn () => $p->dateTime($values['ends_at'] ?? null));
        $endTime = $this->parse($errors, 'end_time', fn () => $p->time($values['end_time'] ?? null));
        $duration = $this->parse($errors, 'duration_minutes', fn () => $p->integer($values['duration_minutes'] ?? null));
        $allDay = $this->parse($errors, 'all_day', fn () => $p->boolean($values['all_day'] ?? null));

        if ($start === null) {
            if (CellParser::isBlank($values['starts_at'] ?? null)) {
                $errors[] = $this->required('starts_at');
            }

            $attributes += ['starts_at' => null, 'ends_at' => null, 'all_day' => false];

            return;
        }

        if ($duration !== null && ($duration < 1 || $duration > 43200)) {
            $errors[] = __('data-transfer.errors.out_of_range', ['field' => $this->label('duration_minutes')]);
            $duration = null;
        }

        $startsAt = $startTime !== null ? $this->at($start->moment, $startTime) : $start->moment;
        $isAllDay = $allDay ?? ($startTime === null && ! $start->hasTime);

        if ($isAllDay) {
            $startsAt = $startsAt->startOfDay();
            $endsAt = ($end?->moment ?? $startsAt)->endOfDay()->startOfSecond();
        } elseif ($end !== null) {
            $endsAt = $endTime !== null ? $this->at($end->moment, $endTime) : $end->moment;

            if (! $end->hasTime && $endTime === null) {
                // An end DATE with no time closes that day.
                $endsAt = $endsAt->endOfDay()->startOfSecond();
            }
        } elseif ($endTime !== null) {
            $endsAt = $this->at($startsAt, $endTime);
        } else {
            $endsAt = $startsAt->addMinutes($duration ?? $defaultMinutes);
        }

        if ($endsAt->lessThanOrEqualTo($startsAt)) {
            $errors[] = __('data-transfer.errors.ends_before_start');
        }

        $attributes['starts_at'] = $startsAt->format('Y-m-d H:i:s');
        $attributes['ends_at'] = $endsAt->format('Y-m-d H:i:s');
        $attributes['all_day'] = $isAllDay;
    }

    /** @param array<int, string> $errors */
    private function resolveChoice(string $target, array $values, ImportContext $context, array &$errors): ?string
    {
        $raw = $context->parser->text($values[$target] ?? null);

        if ($raw === null) {
            // The mapping screen's "same value for every row", when the
            // spreadsheet has no such column or the cell is blank.
            $default = $context->options['defaults'][$target] ?? null;

            if ($default !== null) {
                return (string) $default;
            }

            $errors[] = $this->required($target);

            return null;
        }

        $index = $context->lookups[$target === 'type' ? 'types' : 'statuses'];
        $id = $index[$this->normalise($raw)] ?? null;

        if ($id === null) {
            $errors[] = __('data-transfer.errors.unknown_choice', ['field' => $this->label($target), 'value' => $raw]);
        }

        return $id;
    }

    /** @param array<int, string> $errors */
    private function resolveAdmin(array $values, ImportContext $context, array &$errors): ?string
    {
        $raw = $context->parser->text($values['assigned_to'] ?? null);

        if ($raw === null) {
            return null;
        }

        $admins = $context->lookups['admins'];
        $key = mb_strtolower($raw);
        $id = $admins['email'][$key] ?? $admins['name'][$key] ?? null;

        if ($id === false) {
            $errors[] = __('data-transfer.errors.ambiguous_admin', ['value' => $raw]);

            return null;
        }

        if ($id === null) {
            $errors[] = __('data-transfer.errors.unknown_admin', ['value' => $raw]);
        }

        return $id;
    }

    /**
     * Runs a parse and turns a bad cell into a line error.
     *
     * @param  array<int, string>  $errors
     */
    private function parse(array &$errors, string $target, callable $parse): mixed
    {
        try {
            return $parse();
        } catch (InvalidCell $e) {
            $errors[] = __('data-transfer.errors.invalid_'.$e->expected, ['field' => $this->label($target)]);

            return null;
        }
    }

    private function at(CarbonImmutable $day, string $time): CarbonImmutable
    {
        [$h, $i] = array_map('intval', explode(':', $time));

        return $day->setTime($h, $i);
    }

    /**
     * Label and slug → id, matched without case or accents, so "visita",
     * "Visita" and "VISITA" are one word.
     *
     * @param  \Illuminate\Support\Collection<int, Model>  $rows
     * @return array<string, string>
     */
    private function index($rows): array
    {
        $index = [];

        foreach ($rows as $row) {
            $index[$this->normalise((string) $row->slug)] = (string) $row->id;
            $index[$this->normalise((string) $row->label)] = (string) $row->id;
        }

        return $index;
    }

    private function normalise(string $value): string
    {
        return mb_strtolower(trim(Str::ascii($value)));
    }

    private function required(string $target): string
    {
        return __('data-transfer.errors.required', ['field' => $this->label($target)]);
    }

    private function label(string $target): string
    {
        return __("data-transfer.targets.appointments.{$target}");
    }
}
