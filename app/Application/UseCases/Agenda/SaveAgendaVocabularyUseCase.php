<?php

namespace App\Application\UseCases\Agenda;

use App\Domain\Exceptions\CustomFieldConflictException;
use App\Models\Appointment;
use App\Models\AppointmentStatus;
use App\Models\AppointmentType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Lets a tenant own the words its agenda uses.
 *
 * ## The line runs through the row, and this is where it is enforced
 *
 * `docs/06-tenant-defined-fields.md` §1 uses these two tables as its worked example: on a status,
 * `label`, `color` and `position` are the tenant's, while
 * `counts_as_confirmed` and `is_final` are frozen *because code branches on
 * them*. That is right about MEANING and would be wrong as a write rule — a
 * tenant that cannot say "my 'Contrato assinado' is a confirmed one" gets a
 * status the agenda's counts ignore, which is a worse product than no
 * renaming at all.
 *
 * So the flags are **declarations, not free text**. The tenant assigns a
 * meaning the code owns; the code decides what that meaning does. It is the
 * same shape as `is_filterable` on a custom field: a tenant-set flag with
 * structural consequences.
 *
 * ## What the tenant may NOT change
 *
 * **The slug.** It is generated once from the first label and never again.
 * Seeders and fixtures address these rows by slug, and a handle that moves
 * when somebody fixes a typo is not a handle. This mirrors `num` on a custom
 * field, and for the same reason.
 *
 * ## Nothing is ever deleted
 *
 * `appointments.appointment_status_id` is a real foreign key with rows behind
 * it. Deleting a status in use would either fail loudly or orphan history, so
 * retiring one means `is_active = false`: it stops being offered and every
 * appointment that already has it keeps reading correctly. The same rule the
 * custom-field reconciler follows — add, retire, never drop.
 */
class SaveAgendaVocabularyUseCase
{
    /** Set only at creation; a handle that moves is not a handle. */
    private const IMMUTABLE = ['slug'];

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function saveType(array $attributes, ?AppointmentType $existing = null): AppointmentType
    {
        $model = $existing ?? new AppointmentType();

        return $this->save($model, $attributes, [
            'label', 'color', 'icon', 'position', 'is_active',
            // The tenant's convenience: how long one of these usually takes.
            'default_duration_minutes',
            // Frozen in MEANING, declared by the tenant: whether booking one
            // makes the slot unavailable. A "Call back" blocks nobody's diary.
            'blocks_time',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function saveStatus(array $attributes, ?AppointmentStatus $existing = null): AppointmentStatus
    {
        $model = $existing ?? new AppointmentStatus();

        return $this->save($model, $attributes, [
            'label', 'color', 'position', 'is_active',
            // Both frozen in meaning and declared by the tenant.
            // `counts_as_confirmed` is what BuildAgendaUseCase::counts() reads;
            // `is_final` is what stops a status transitioning further.
            'counts_as_confirmed', 'is_final',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, string>  $writable
     */
    private function save(Model $model, array $attributes, array $writable): Model
    {
        $isNew = ! $model->exists;

        if ($isNew) {
            $model->slug = $this->uniqueSlug($model, (string) ($attributes['label'] ?? ''));
        }

        foreach ($writable as $field) {
            if (array_key_exists($field, $attributes)) {
                $model->{$field} = $attributes[$field];
            }
        }

        // Appending rather than colliding: two rows sharing a position sort
        // arbitrarily, and the tenant sees the list reorder itself between
        // page loads for no reason they can name.
        if ($isNew && ! array_key_exists('position', $attributes)) {
            $model->position = ((int) $model::query()->max('position')) + 1;
        }

        $model->save();

        return $model;
    }

    /**
     * Retire a row rather than delete it.
     *
     * Returns the number of appointments still carrying it, so the caller can
     * say "hidden, and 42 appointments keep it" instead of implying the word
     * has gone from the product.
     *
     * @throws CustomFieldConflictException when it is the last active one
     */
    public function retire(Model $model, string $foreignKey): int
    {
        $stillActive = $model::query()->where('is_active', true)->where('id', '!=', $model->id)->count();

        if ($stillActive === 0) {
            // An agenda with no statuses left cannot record anything. Refusing
            // with a reason beats a 500 from the next appointment saved.
            throw new CustomFieldConflictException(
                'This is the last active one. Add another before retiring it.'
            );
        }

        $inUse = Appointment::query()->where($foreignKey, $model->id)->count();

        $model->is_active = false;
        $model->save();

        return $inUse;
    }

    /**
     * A stable handle derived once from the first label.
     *
     * Falls back to a random suffix rather than failing: a tenant naming two
     * statuses "Concluído" and "concluido" is not doing anything wrong, and
     * the unique index would otherwise reject the second with a message about
     * a column they have never seen.
     */
    private function uniqueSlug(Model $model, string $label): string
    {
        $base = Str::slug($label) ?: 'item';
        $slug = $base;
        $n = 2;

        while ($model::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$n++;
        }

        return Str::limit($slug, 64, '');
    }
}
