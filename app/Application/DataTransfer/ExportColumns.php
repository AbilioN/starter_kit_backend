<?php

namespace App\Application\DataTransfer;

use App\Application\CustomFields\FieldViewer;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Domain\CustomFields\CustomFieldHostRegistry;
use App\Helpers\Settings;

/**
 * The columns one person may put in an export.
 *
 * The entity's own, then every tenant-defined field the projector shows this
 * person — a hidden field is not offered, and asked for by name it is
 * refused, because an export that could name a column the screen hides
 * would be the bypass the projector exists to prevent.
 */
class ExportColumns
{
    public function __construct(
        private ProjectCustomFieldsUseCase $projector,
        private CustomFieldHostRegistry $customHosts,
    ) {}

    /** @return array<int, array{key: string, label: string, custom: bool, type: string|null}> */
    public function forViewer(TransferHostInterface $host, FieldViewer $viewer): array
    {
        $columns = [];

        foreach ($host->exportColumns() as $key) {
            $columns[] = [
                'key' => $key,
                'label' => __("data-transfer.columns.{$host->key()}.{$key}"),
                'custom' => false,
                'type' => null,
            ];
        }

        $customHost = $this->customHosts->get($host->key());

        if ($customHost !== null && (bool) Settings::get($customHost->featureFlag(), true)) {
            foreach ($this->projector->context($host->key(), $viewer) as $field) {
                $columns[] = [
                    'key' => $field['key'],
                    'label' => (string) ($field['label'] ?: $field['key']),
                    'custom' => true,
                    'type' => $field['type'],
                ];
            }
        }

        return $columns;
    }
}
