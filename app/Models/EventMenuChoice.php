<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * An option picked in an event's menu, per group (root docs/30 §4.2).
 * Replaced as a whole on every save; the event menu's audited row and its
 * version are what record the change.
 */
class EventMenuChoice extends Model
{
    use HasUuids;

    protected $fillable = ['event_menu_id', 'group_id', 'option_id'];
}
