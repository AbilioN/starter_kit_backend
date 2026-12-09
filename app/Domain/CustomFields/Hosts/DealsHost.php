<?php

namespace App\Domain\CustomFields\Hosts;

use App\Domain\CustomFields\CustomFieldHostInterface;
use App\Domain\CustomFields\HostCeilings;
use App\Domain\CustomFields\Hosts\Concerns\OwnedByAssigneeOrCreator;
use App\Domain\CustomFields\RowScopedHostInterface;
use App\Models\Deal;

/**
 * Deals as a custom-field host. For a wedding venue, "event date", "guests"
 * and "ceremony type" live here as tenant-defined fields until availability
 * becomes first-class (`docs/27` §7, step 4).
 */
final class DealsHost implements CustomFieldHostInterface, RowScopedHostInterface
{
    use OwnedByAssigneeOrCreator;

    public function key(): string
    {
        return 'deals';
    }

    public function table(): string
    {
        return 'deals';
    }

    public function modelClass(): string
    {
        return Deal::class;
    }

    public function writePermission(): string
    {
        return 'deal-update';
    }

    public function featureFlag(): string
    {
        return 'features.custom_fields_deals';
    }

    public function slots(): array
    {
        return [
            'card.badges' => 'Chips along the bottom of the deal card, on the board',
        ];
    }

    public function sections(): array
    {
        return [
            'general' => 'General',
            'event' => 'Event',
            'notes' => 'Notes',
        ];
    }

    public function reservedColumns(): array
    {
        return [
            'id',
            'contact_id', 'pipeline_id', 'stage_id',
            'title', 'value', 'currency',
            'assigned_admin_id', 'created_by_admin_id', 'source',
            'won_at', 'lost_at', 'lost_reason', 'stage_changed_at',
            'created_at', 'updated_at', 'deleted_at',
        ];
    }

    public function readAllPermission(): string
    {
        return 'deal-read-all';
    }

    /**
     * A masked deal keeps its place on the board — its stage and whose it
     * is — so column counts stay honest. Its title, contact, fields and its
     * VALUE go: what a colleague is about to sell, and for how much, is
     * exactly what a restricted role is restricted from. Column totals are
     * therefore summed over the deals the reader can read (BuildDealBoardUseCase),
     * never over every deal, or subtracting the visible ones would reveal the rest.
     */
    public function keysVisibleWhenMasked(): array
    {
        return [
            'id',
            'pipeline_id', 'stage_id', 'stage', 'outcome',
            'assigned_admin_id', 'assigned_to',
            'stage_changed_at', 'created_at',
        ];
    }

    public function ceilings(): HostCeilings
    {
        return new HostCeilings;
    }
}
