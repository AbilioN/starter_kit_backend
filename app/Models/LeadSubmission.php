<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One lead a form brought in (root docs/35 §2). Honeypot hits and repeats
 * collapsed into an earlier lead leave no row. No IP address is kept.
 */
class LeadSubmission extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = [
        'lead_form_id', 'contact_id', 'deal_id', 'fingerprint',
        'page_url', 'utm', 'consent_text', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'utm' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function form(): BelongsTo
    {
        return $this->belongsTo(LeadForm::class, 'lead_form_id')->withTrashed();
    }
}
