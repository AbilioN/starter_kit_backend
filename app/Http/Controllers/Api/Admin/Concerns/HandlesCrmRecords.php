<?php

namespace App\Http\Controllers\Api\Admin\Concerns;

use App\Application\CustomFields\FieldViewer;
use App\Application\CustomFields\FieldViewerFactory;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Application\UseCases\CustomField\ValidateCustomFieldValuesUseCase;
use App\Domain\Exceptions\AuthorizationException;
use App\Domain\ValueObjects\ListQuery;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * What the contact, deal and activity controllers share: the reader as a
 * FieldViewer, the row rule, and tenant-defined values in and out — the same
 * steps AppointmentController takes, written once for the CRM's nouns.
 *
 * @property FieldViewerFactory $viewers
 * @property ProjectCustomFieldsUseCase $customFields
 * @property ValidateCustomFieldValuesUseCase $customFieldValidator
 */
trait HandlesCrmRecords
{
    protected function viewer(Request $request): FieldViewer
    {
        return $this->viewers->forAdmin($request->user());
    }

    protected function ensureReadable(Request $request, string $hostKey, Model $record, string $message): void
    {
        if (! $this->customFields->readable($hostKey, $record, $this->viewer($request))) {
            throw new AuthorizationException($message);
        }
    }

    protected function validateCustomFields(Request $request, string $hostKey, bool $partial): void
    {
        $this->customFieldValidator->execute(
            $hostKey,
            (array) $request->input('custom', []),
            $this->viewer($request),
            $partial,
        );
    }

    /** @return array<int, string> the keys submitted that this reader may not write */
    protected function writeCustomFields(Request $request, string $hostKey, Model $record): array
    {
        $submitted = (array) $request->input('custom', []);

        if ($submitted === []) {
            return [];
        }

        $writable = $this->customFields->writableColumns($hostKey, $this->viewer($request));
        $record->setTenantFieldValues($submitted, $writable);
        $record->save();

        return array_values(array_diff(array_keys($submitted), $writable));
    }

    /** @return array<string, mixed> */
    protected function customFieldPayload(Request $request, string $hostKey, Model $record, array $ignored = []): array
    {
        $viewer = $this->viewer($request);

        return array_filter([
            'custom_fields' => $this->customFields->context($hostKey, $viewer),
            'custom' => $this->customFields->values($hostKey, $record, $viewer),
            'ignored_fields' => $ignored ?: null,
        ], fn ($v) => $v !== null);
    }

    /** The search/sort part of a list request. */
    protected function listQuery(array $validated): ListQuery
    {
        return new ListQuery(
            search: $validated['q'] ?? null,
            sort: $validated['sort'] ?? 'created_at',
            direction: $validated['direction'] ?? ListQuery::DESC,
        );
    }

    /** @return array<string, mixed> the rules every CRM list accepts */
    protected function listRules(array $sortable): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'sort' => ['sometimes', 'string', 'in:'.implode(',', $sortable)],
            'direction' => ['sometimes', 'string', 'in:asc,desc'],
            // `me` stands for whoever is asking, so one saved filter means
            // "mine" for everyone who opens it; `none` is the unassigned.
            'assigned' => ['sometimes', 'nullable', 'string', 'max:36'],
            // The tenant's own fields: shape only here, the catalogue decides
            // per reader (FilterByCustomFieldsUseCase).
            'custom' => ['sometimes', 'array'],
        ];
    }
}
