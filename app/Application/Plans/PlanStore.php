<?php

namespace App\Application\Plans;

use App\Domain\Plans\PlanOwner;
use App\Models\Admin;
use App\Models\PlanDocument;
use App\Models\Resource;

/**
 * Reading the versioned plan store (root docs/28 §6): the latest version of
 * an owner's document, and who saved it.
 */
class PlanStore
{
    public function latest(string $ownerType, string $ownerId): ?PlanDocument
    {
        return PlanDocument::query()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->orderByDesc('version')
            ->first();
    }

    /**
     * A space's current shell: what every layout and event plan of it draws
     * underneath. Version 0 is an empty room.
     *
     * @return array{version: int, document: array<string, mixed>, summary: array<string, mixed>|null, updated_at: ?string, updated_by: ?array}
     */
    public function structure(Resource $resource): array
    {
        $latest = $this->latest(PlanOwner::STRUCTURE, (string) $resource->id);

        return $latest === null
            ? ['version' => 0, 'document' => PlanOwner::emptyDocument(), 'summary' => null, 'updated_at' => null, 'updated_by' => null]
            : $this->present($latest);
    }

    /** @return array{version: int, document: array<string, mixed>, summary: array<string, mixed>|null, updated_at: ?string, updated_by: ?array} */
    public function present(PlanDocument $document): array
    {
        return [
            'version' => $document->version,
            'document' => self::withObjects($document->document),
            'summary' => self::summaryWithObjects($document->summary),
            'updated_at' => $document->created_at?->toIso8601String(),
            'updated_by' => $this->author($document->created_by_admin_id),
        ];
    }

    /** @return array{id: string, name: string}|null */
    public function author(?string $adminId): ?array
    {
        if ($adminId === null) {
            return null;
        }

        $admin = Admin::find($adminId);

        return $admin === null ? null : ['id' => (string) $admin->id, 'name' => (string) $admin->name];
    }

    /**
     * An empty `icons` decodes from storage as `[]`; readers expect an object.
     *
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    public static function withObjects(array $document): array
    {
        if (($document['icons'] ?? []) === []) {
            $document['icons'] = (object) [];
        }

        return $document;
    }

    /**
     * Same for a summary's `sections`.
     *
     * @param  array<string, mixed>|null  $summary
     * @return array<string, mixed>|null
     */
    public static function summaryWithObjects(?array $summary): ?array
    {
        if ($summary !== null && ($summary['sections'] ?? []) === []) {
            $summary['sections'] = (object) [];
        }

        return $summary;
    }
}
