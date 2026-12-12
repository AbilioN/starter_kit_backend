<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A guest's dish in a `per_guest` group, only when a person chose it (root
 * docs/30 §4.5); otherwise the dish is suggested from the guest's tags on
 * read. A guest's data: deliberately NOT audited, and deleted with the guest.
 */
class EventGuestChoice extends Model
{
    use HasUuids;

    protected $fillable = ['guest_id', 'group_id', 'option_id'];
}
