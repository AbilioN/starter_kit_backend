<?php

namespace App\Models;

use App\Application\UseCases\Events\ChangeBookingStateUseCase;
use App\Application\UseCases\Platform\GrantPortalAccessUseCase;
use App\Models\Concerns\HasTenantFields;
use App\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One opportunity with one contact, moving through a pipeline.
 *
 * Stage changes go through MoveDealToStageUseCase, which keeps `won_at`,
 * `lost_at` and `stage_changed_at` true to the stage's outcome. The history
 * row is written here, on the model, so that no path — the board, an edit,
 * an import — can move a deal without leaving one.
 */
class Deal extends Model
{
    use HasAuditLog, HasTenantFields, HasUuids, SoftDeletes;

    protected $fillable = [
        'contact_id', 'pipeline_id', 'stage_id',
        'title', 'value', 'currency',
        'assigned_admin_id', 'created_by_admin_id', 'source',
        'won_at', 'lost_at', 'lost_reason', 'stage_changed_at',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'decimal:2',
            'won_at' => 'datetime',
            'lost_at' => 'datetime',
            'stage_changed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // `created` and `updated` separately, not `saved`: see Appointment.
        //
        // Entering a stage that grants the portal is the match (root docs/29
        // §5.4): on the model, like the history row, so no path can move a
        // deal there without it. Leaving the stage never removes access.
        static::created(function (self $deal) {
            $deal->recordStageTransition(null);
            app(GrantPortalAccessUseCase::class)->dealEnteredStage($deal);
        });

        static::updated(function (self $deal) {
            if ($deal->wasChanged('stage_id')) {
                $deal->recordStageTransition($deal->getOriginal('stage_id'));
                app(GrantPortalAccessUseCase::class)->dealEnteredStage($deal);
            }

            // Losing a deal lets its date HOLDS go (root docs/28 §3.2), never
            // its confirmed bookings: a signed contract does not disappear
            // because a card was dragged. On the model, like the history row,
            // so every path that loses a deal does it.
            if ($deal->wasChanged('lost_at') && $deal->lost_at !== null) {
                app(ChangeBookingStateUseCase::class)->releaseDealHolds($deal, 'lost');
            }
        });

        static::deleted(fn (self $deal) => app(ChangeBookingStateUseCase::class)->releaseDealHolds($deal, 'deleted'));
    }

    private function recordStageTransition(?string $fromId): void
    {
        DB::connection($this->getConnectionName())->table('deal_stage_history')->insert([
            'id' => (string) Str::uuid(),
            'deal_id' => $this->id,
            'from_stage_id' => $fromId,
            'to_stage_id' => $this->stage_id,
            'from_label' => $fromId === null ? null : PipelineStage::find($fromId)?->name,
            'to_label' => PipelineStage::find($this->stage_id)?->name ?? '(unknown)',
            // Null when nobody is signed in: a false actor is worse than none.
            'changed_by_admin_id' => Auth::id(),
            'created_at' => now(),
        ]);
    }

    public function setCurrencyAttribute(?string $value): void
    {
        $this->attributes['currency'] = $value === null || trim($value) === '' ? null : strtoupper(trim($value));
    }

    protected function getModelIdentifier(): string
    {
        return (string) ($this->title ?? $this->id);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(Pipeline::class);
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(PipelineStage::class, 'stage_id');
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(ResourceBooking::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
    }

    public function assignedAdmin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'assigned_admin_id');
    }
}
