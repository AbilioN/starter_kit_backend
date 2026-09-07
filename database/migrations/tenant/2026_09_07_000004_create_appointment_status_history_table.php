<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who moved this appointment, from what, to what, and when.
 *
 * The audit log records that an appointment was updated; it does not answer
 * "how did this booking become a no-show and who said so", which is the
 * question a supervisor actually asks. MADCRM keeps a per-record status
 * history for exactly this reason and its own write-up says retrofitting one
 * is miserable — so it goes in now, cheap, before there is history to
 * reconstruct.
 *
 * Separate from `audit_logs` on purpose. That table is IMMUTABLE by
 * cross-cutting decision and records who did what to the business's data; this
 * one is a queryable timeline of one column and is prunable. Conflating them
 * would put a retention policy on a table that must not have one.
 *
 * No foreign key to `appointment_statuses`: a status is retired rather than
 * deleted, so the reference stays resolvable — but the LABEL is copied in
 * anyway, because a history that reads "moved to (deleted)" answers nothing.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        Schema::create('appointment_status_history', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('appointment_id');

            $table->string('from_status_id', 36)->nullable();
            $table->string('to_status_id', 36);
            // Copied at the moment of the change. A status can be renamed
            // afterwards, and a timeline that silently rewrites its own past
            // to match today's vocabulary is worse than no timeline.
            $table->string('from_label')->nullable();
            $table->string('to_label');

            // Nullable because not every transition has a person behind it: a
            // scheduled sweep or an import moves rows too, and recording a
            // false actor is worse than recording none.
            $table->string('changed_by_admin_id', 36)->nullable();

            $table->timestamp('created_at')->nullable();

            $table->foreign('appointment_id')->references('id')->on('appointments')->cascadeOnDelete();
            // The question is always "this appointment's history, newest
            // first"; nothing reads it any other way.
            $table->index(['appointment_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointment_status_history');
    }
};
