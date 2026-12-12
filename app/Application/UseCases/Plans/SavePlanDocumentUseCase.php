<?php

namespace App\Application\UseCases\Plans;

use App\Application\Plans\PlanCatalogue;
use App\Application\Plans\PlanStore;
use App\Domain\Exceptions\EventConflictException;
use App\Domain\Exceptions\PlanVersionConflictException;
use App\Domain\Plans\PlanDocumentNormalizer;
use App\Domain\Plans\PlanOwner;
use App\Domain\Plans\PlanSummaryCalculator;
use App\Models\EventPlan;
use App\Models\PlanDocument;
use App\Models\Resource;
use App\Models\SeatAssignment;
use App\Models\SpaceLayout;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The one way a plan document is saved (root docs/28 §6).
 *
 * - **A version check, no live co-editing.** The caller sends the version it
 *   started from. The owner's row is locked, its current version compared,
 *   and a mismatch is a 409 naming who saved in between — never a silent
 *   overwrite of a colleague's work.
 * - **Every document is normalised** (PlanDocumentNormalizer) whoever made
 *   it, and its summary computed here, on the server, so capacity and the
 *   bill of extras cannot be claimed by a client.
 * - **The document never reaches the audit log.** The new version goes to
 *   `plan_documents`, which is not audited; the owner row's update (version,
 *   capacity, extras) is what `HasAuditLog` records.
 */
class SavePlanDocumentUseCase
{
    /** Versions kept per document; older ones are pruned on save. */
    public const KEEP_VERSIONS = 30;

    public function __construct(
        private PlanDocumentNormalizer $normalizer,
        private PlanSummaryCalculator $summaries,
        private PlanCatalogue $catalogue,
        private PlanStore $store,
    ) {}

    public function saveStructure(Resource $resource, int $baseVersion, mixed $document, ?string $adminId): PlanDocument
    {
        $normalised = $this->normalizer->normalize($document, PlanOwner::STRUCTURE);
        $summary = $this->summaries->summarize($normalised, PlanOwner::STRUCTURE, $this->catalogue->summaryMap());

        return DB::transaction(function () use ($resource, $baseVersion, $normalised, $summary, $adminId) {
            /** @var Resource $locked */
            $locked = Resource::whereKey($resource->id)->lockForUpdate()->firstOrFail();
            $this->assertCurrent(PlanOwner::STRUCTURE, $locked, (int) $locked->structure_version, $baseVersion);

            $saved = $this->append(PlanOwner::STRUCTURE, (string) $locked->id, $locked->structure_version + 1, $normalised, $summary, $adminId);

            $locked->update([
                'structure_version' => $saved->version,
                'area_m2' => $summary['area_m2'],
            ]);

            return $saved;
        });
    }

    /**
     * @param  int|null  $structureVersion  the shell the editor drew against; the current one when not given
     */
    public function saveLayout(SpaceLayout $layout, int $baseVersion, mixed $document, ?int $structureVersion, ?string $adminId): PlanDocument
    {
        $resource = $layout->resource;
        $structure = $this->store->structure($resource);
        $normalised = $this->normalizer->normalize($document, PlanOwner::LAYOUT, $structure['document']['bounds']);
        $summary = $this->summaries->summarize($normalised, PlanOwner::LAYOUT, $this->catalogue->summaryMap());
        $drawnAgainst = min($structureVersion ?? $structure['version'], $structure['version']);

        return DB::transaction(function () use ($layout, $baseVersion, $normalised, $summary, $adminId, $drawnAgainst) {
            /** @var SpaceLayout $locked */
            $locked = SpaceLayout::whereKey($layout->id)->lockForUpdate()->firstOrFail();
            $this->assertCurrent(PlanOwner::LAYOUT, $locked, (int) $locked->current_version, $baseVersion);

            $saved = $this->append(PlanOwner::LAYOUT, (string) $locked->id, $locked->current_version + 1, $normalised, $summary, $adminId);

            $locked->update([
                'current_version' => $saved->version,
                'structure_version' => $drawnAgainst,
                'capacity_seated' => $summary['seats'],
                'capacity_standing' => $summary['standing'],
                'element_count' => $summary['element_count'],
                'extras_total' => $summary['extras_total'],
            ]);

            return $saved;
        });
    }

    /**
     * A new layout starting from another one's current document (a copy, not
     * a link: the two are edited apart from then on).
     */
    public function copyLayout(SpaceLayout $from, SpaceLayout $to, ?string $adminId): ?PlanDocument
    {
        $source = $this->store->latest(PlanOwner::LAYOUT, (string) $from->id);

        if ($source === null) {
            return null;
        }

        return $this->saveLayout($to, (int) $to->current_version, $source->document, $from->structure_version, $adminId);
    }

    /**
     * An event's own plan (root docs/28 §6, §9, §14). Two things are checked
     * under the plan's lock, against the seats the new document keeps:
     *
     * - **A sold seat cannot be drawn away** — 409 `sold_seat`. A sale is a
     *   contract: move or cancel it first.
     * - **A guest who would lose their seat is warned about first** — 409
     *   `unseat_required` listing them, until the save is repeated with
     *   `$unseatConfirmed`. Then they become unseated; nothing is deleted
     *   silently.
     */
    public function saveEvent(EventPlan $plan, int $baseVersion, mixed $document, ?int $structureVersion, bool $unseatConfirmed, ?string $adminId): PlanDocument
    {
        $resource = $plan->booking->resource;
        $structure = $this->store->structure($resource);
        $normalised = $this->normalizer->normalize($document, PlanOwner::EVENT, $structure['document']['bounds']);
        $summary = $this->summaries->summarize($normalised, PlanOwner::EVENT, $this->catalogue->summaryMap());
        $drawnAgainst = min($structureVersion ?? $structure['version'], $structure['version']);

        $seatIds = [];

        foreach ($normalised['elements'] as $element) {
            foreach ($element['seats'] ?? [] as $seat) {
                $seatIds[$seat['id']] = true;
            }
        }

        return DB::transaction(function () use ($plan, $baseVersion, $normalised, $summary, $adminId, $drawnAgainst, $seatIds, $unseatConfirmed) {
            /** @var EventPlan $locked */
            $locked = EventPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $this->assertCurrent(PlanOwner::EVENT, $locked, (int) $locked->current_version, $baseVersion);

            $lost = SeatAssignment::query()
                ->with(['guest:id,name', 'sale:id'])
                ->where('event_plan_id', $locked->id)
                ->get()
                ->reject(fn (SeatAssignment $a) => isset($seatIds[$a->seat_id]));

            $sold = $lost->whereNotNull('sale_id');

            if ($sold->isNotEmpty()) {
                throw new EventConflictException(
                    trans_choice('events.sold_seat_removed', $sold->count(), ['count' => $sold->count()]),
                    'sold_seat',
                    ['seats' => $sold->pluck('seat_id')->values()->all()],
                );
            }

            if ($lost->isNotEmpty() && ! $unseatConfirmed) {
                throw new EventConflictException(
                    trans_choice('events.guests_lose_seat', $lost->count(), ['count' => $lost->count()]),
                    'unseat_required',
                    ['guests' => $lost->map(fn (SeatAssignment $a) => [
                        'guest_id' => (string) $a->guest_id,
                        'name' => $a->guest?->name,
                        'seat_id' => $a->seat_id,
                    ])->values()->all()],
                );
            }

            foreach ($lost as $assignment) {
                $assignment->delete();
            }

            $saved = $this->append(PlanOwner::EVENT, (string) $locked->id, $locked->current_version + 1, $normalised, $summary, $adminId);

            $locked->update([
                'current_version' => $saved->version,
                'structure_version' => $drawnAgainst,
                'capacity_seated' => $summary['seats'],
                'capacity_standing' => $summary['standing'],
                'extras_total' => $summary['extras_total'],
            ]);

            if ($lost->isNotEmpty()) {
                $locked->refreshCounts();
            }

            return $saved;
        });
    }

    /** Booking copies the layout (§6): a snapshot, edited apart from then on. */
    public function copyLayoutIntoEvent(SpaceLayout $layout, EventPlan $plan, ?string $adminId): ?PlanDocument
    {
        $source = $this->store->latest(PlanOwner::LAYOUT, (string) $layout->id);

        if ($source === null) {
            return null;
        }

        $plan->update(['source_layout_id' => $layout->id, 'source_layout_version' => $source->version]);

        return $this->saveEvent($plan, (int) $plan->current_version, $source->document, $layout->structure_version, true, $adminId);
    }

    private function assertCurrent(string $ownerType, Model $owner, int $current, int $base): void
    {
        if ($current === $base) {
            return;
        }

        $latest = $this->store->latest($ownerType, (string) $owner->getKey());

        throw new PlanVersionConflictException(
            $current,
            $this->store->author($latest?->created_by_admin_id),
            $latest?->created_at?->toIso8601String(),
        );
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array<string, mixed>  $summary
     */
    private function append(string $ownerType, string $ownerId, int $version, array $document, array $summary, ?string $adminId): PlanDocument
    {
        $saved = PlanDocument::create([
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'version' => $version,
            'schema' => 1,
            'document' => $document,
            'summary' => $summary,
            'created_by_admin_id' => $adminId,
        ]);

        // Old versions are plain rows of an unaudited store: a bulk delete
        // bypasses no audit trail here.
        PlanDocument::query()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->where('version', '<=', $version - self::KEEP_VERSIONS)
            ->delete();

        return $saved;
    }
}
