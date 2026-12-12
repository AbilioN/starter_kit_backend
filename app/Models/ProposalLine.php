<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a proposal (root docs/32 §2): a space, a menu, an extra from
 * the catalogue, a custom line or a discount (whose total is negative).
 *
 * A `per_guest` line takes the proposal's `guests_estimate` as its quantity.
 * Not audited on its own: a draft's lines are replaced on every save, and the
 * proposal's own audited row carries the totals they add up to.
 */
class ProposalLine extends Model
{
    use HasUuids;

    public const SPACE = 'space';

    public const MENU = 'menu';

    public const EXTRA = 'extra';

    public const CUSTOM = 'custom';

    public const DISCOUNT = 'discount';

    public const KINDS = [self::SPACE, self::MENU, self::EXTRA, self::CUSTOM, self::DISCOUNT];

    protected $fillable = ['proposal_id', 'position', 'kind', 'ref', 'description', 'quantity', 'per_guest', 'unit_price', 'total'];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'quantity' => 'decimal:2',
            'per_guest' => 'boolean',
            'unit_price' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }

    public function proposal(): BelongsTo
    {
        return $this->belongsTo(Proposal::class);
    }
}
