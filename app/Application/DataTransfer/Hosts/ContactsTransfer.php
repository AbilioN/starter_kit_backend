<?php

namespace App\Application\DataTransfer\Hosts;

use App\Application\DataTransfer\ImportContext;
use App\Application\DataTransfer\RowOutcome;
use App\Application\DataTransfer\TransferHostInterface;
use App\Domain\ValueObjects\ListQuery;
use App\Models\Activity;
use App\Models\Admin;
use App\Models\Contact;
use App\Models\Deal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Contacts in and out of a spreadsheet (root docs/27 §4.2): the list of
 * inquiries a business already keeps somewhere, brought in on day one.
 *
 * No duplicate check, on purpose. A contact's e-mail is not unique — a family
 * shares one — so two lines with one address are two people, and refusing
 * the second would lose one of them. A file imported twice is what undo is
 * for.
 *
 * Exports go through the contacts row rule by host key, like every export:
 * a colleague's contacts are counted in `withheld_count`, never written.
 */
final class ContactsTransfer implements TransferHostInterface
{
    public function key(): string
    {
        return 'contacts';
    }

    public function importPermission(): string
    {
        return 'contact-create';
    }

    public function undoPermission(): string
    {
        return 'contact-delete';
    }

    public function exportPermission(): string
    {
        return 'contact-read';
    }

    public function featureFlag(): ?string
    {
        return null;
    }

    public function importTargets(): array
    {
        return [
            ['key' => 'name', 'type' => 'text', 'required' => true],
            ['key' => 'email', 'type' => 'email', 'required' => false],
            ['key' => 'phone', 'type' => 'text', 'required' => false],
            ['key' => 'organization', 'type' => 'text', 'required' => false],
            ['key' => 'locale', 'type' => 'locale', 'required' => false],
            ['key' => 'assigned_to', 'type' => 'admin', 'required' => false],
        ];
    }

    public function defaultChoices(): array
    {
        return [];
    }

    public function prepare(array $rows, ImportContext $context): void
    {
        if (isset($context->lookups['admins'])) {
            return;
        }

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

    public function evaluate(array $values, ImportContext $context): RowOutcome
    {
        $errors = [];
        $parser = $context->parser;

        $name = $parser->text($values['name'] ?? null);

        if ($name === null) {
            $errors[] = $this->required('name');
        } elseif (mb_strlen($name) > 255) {
            $errors[] = $this->tooLong('name', 255);
        }

        $email = $parser->text($values['email'] ?? null);

        if ($email !== null && (mb_strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            $errors[] = __('data-transfer.errors.invalid_email', ['value' => $email]);
        }

        $phone = $parser->text($values['phone'] ?? null);

        if ($phone !== null && (Contact::normalizePhone($phone) === null || mb_strlen((string) Contact::normalizePhone($phone)) > 32)) {
            $errors[] = __('data-transfer.errors.invalid_phone', ['value' => $phone]);
        }

        $organization = $parser->text($values['organization'] ?? null);

        if ($organization !== null && mb_strlen($organization) > 255) {
            $errors[] = $this->tooLong('organization', 255);
        }

        return new RowOutcome(
            attributes: [
                'name' => $name,
                'email' => $email,
                'phone' => $phone,
                'organization' => $organization,
                'locale' => $this->locale($parser->text($values['locale'] ?? null), $errors),
                'assigned_admin_id' => $this->admin($parser->text($values['assigned_to'] ?? null), $context, $errors),
            ],
            errors: $errors,
        );
    }

    public function make(array $attributes, ImportContext $context): Model
    {
        $contact = new Contact;
        $contact->fill([
            ...$attributes,
            'source' => 'import',
            'created_by_admin_id' => $context->admin->id,
        ]);

        return $contact;
    }

    /**
     * Soft-deleted, like a delete from the list — but only if untouched: a
     * contact edited since, given a deal, or with a call logged on it is
     * somebody's work after the fact, and undo keeps it.
     */
    public function undo(array $recordIds, \DateTimeInterface $importedAt): array
    {
        $outcome = array_fill_keys($recordIds, 'gone');

        $withDeals = array_flip(Deal::withTrashed()->whereIn('contact_id', $recordIds)->pluck('contact_id')->map(fn ($id) => (string) $id)->all());
        $withActivity = array_flip(Activity::query()->whereIn('contact_id', $recordIds)->pluck('contact_id')->map(fn ($id) => (string) $id)->all());

        foreach (Contact::query()->whereIn('id', $recordIds)->get() as $contact) {
            $id = (string) $contact->id;

            $touched = isset($withDeals[$id])
                || isset($withActivity[$id])
                || $contact->user_id !== null
                || $contact->updated_at?->greaterThan($importedAt);

            if ($touched) {
                $outcome[$id] = 'kept';

                continue;
            }

            $contact->delete();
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
            'name', 'email', 'phone', 'organization', 'locale', 'source',
            'assigned_to', 'assigned_to_email', 'created_at', 'id',
        ];
    }

    public function exportFilterRules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'source' => ['sometimes', 'nullable', 'in:'.implode(',', Contact::SOURCES)],
            'assigned_admin_ids' => ['sometimes', 'nullable', 'array', 'max:100'],
            'assigned_admin_ids.*' => ['string', 'max:36'],
        ];
    }

    public function exportQuery(array $filters, Admin $admin): Builder
    {
        $pattern = (new ListQuery(search: $filters['search'] ?? null))->containsPattern();
        $assignees = array_map(
            fn ($id) => $id === 'me' ? (string) $admin->id : $id,
            (array) ($filters['assigned_admin_ids'] ?? []),
        );

        return Contact::query()
            ->with('assignedAdmin:id,name,email')
            ->when($pattern, fn ($q) => $q->where(fn ($w) => $w
                ->whereRaw(ListQuery::likeClause('name'), [$pattern])
                ->orWhereRaw(ListQuery::likeClause('email'), [$pattern])
                ->orWhereRaw(ListQuery::likeClause('organization'), [$pattern])))
            ->when($filters['source'] ?? null, fn ($q, $source) => $q->where('source', $source))
            ->when($assignees !== [], fn ($q) => $q->whereIn('assigned_admin_id', $assignees));
    }

    public function exportSortColumn(): string
    {
        return 'created_at';
    }

    public function exportValue(Model $record, string $column, string $locale): mixed
    {
        return match ($column) {
            'created_at' => $record->created_at?->format('Y-m-d H:i'),
            'assigned_to' => $record->assignedAdmin?->name,
            'assigned_to_email' => $record->assignedAdmin?->email,
            default => $record->getAttribute($column),
        };
    }

    private function locale(?string $raw, array &$errors): ?string
    {
        if ($raw === null) {
            return null;
        }

        // "pt-BR", "pt_BR" and "PT" all mean the one Portuguese we speak.
        $candidate = strtolower(substr(str_replace('_', '-', $raw), 0, 2));

        if (in_array($candidate, config('app.available_locales', []), true)) {
            return $candidate;
        }

        $errors[] = __('data-transfer.errors.invalid_locale', [
            'value' => $raw,
            'allowed' => implode(', ', config('app.available_locales', [])),
        ]);

        return null;
    }

    private function admin(?string $raw, ImportContext $context, array &$errors): ?string
    {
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

    private function required(string $target): string
    {
        return __('data-transfer.errors.required', ['field' => __("data-transfer.targets.contacts.{$target}")]);
    }

    private function tooLong(string $target, int $max): string
    {
        return __('data-transfer.errors.too_long', ['field' => __("data-transfer.targets.contacts.{$target}"), 'max' => $max]);
    }
}
