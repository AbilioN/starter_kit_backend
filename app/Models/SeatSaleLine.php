<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One seat of a sale, at the label, section and price it was sold at. */
class SeatSaleLine extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = ['sale_id', 'seat_id', 'seat_label', 'section', 'price'];

    protected function casts(): array
    {
        return ['price' => 'decimal:2'];
    }
}
