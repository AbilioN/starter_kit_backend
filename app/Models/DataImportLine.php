<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One spreadsheet line's outcome in one run of an import. */
class DataImportLine extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'errors' => 'array',
            'line' => 'integer',
        ];
    }
}
