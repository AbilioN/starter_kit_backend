<?php

namespace App\Models;

use App\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** The price of a seat in one section of an event (`''` is the default). */
class EventSeatPrice extends Model
{
    use HasAuditLog, HasUuids;

    protected $fillable = ['event_plan_id', 'section', 'price'];

    protected function casts(): array
    {
        return ['price' => 'decimal:2'];
    }
}
