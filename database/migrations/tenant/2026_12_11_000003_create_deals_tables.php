<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deals: the third noun (`docs/25` decision gate, answered in `docs/27`).
 *
 * A deal is one opportunity with one contact — a wedding, a corporate
 * dinner, a show. A contact can have several over the years. What a vertical
 * needs on top of this (event date, number of guests) is a tenant-defined
 * field: `deals` is a custom-field host.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->create('deals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('contact_id')->constrained('contacts');
            $table->foreignUuid('pipeline_id')->constrained('pipelines');
            $table->foreignUuid('stage_id')->constrained('pipeline_stages');
            $table->string('title');
            $table->decimal('value', 14, 2)->nullable();
            // ISO 4217. Null means the tenant's own currency.
            $table->char('currency', 3)->nullable();

            $table->string('assigned_admin_id', 36)->nullable();
            $table->string('created_by_admin_id', 36)->nullable();
            $table->string('source', 16)->default('manual');

            // Written by MoveDealToStageUseCase from the stage's `outcome`,
            // and cleared when a deal is reopened, so "won this month" is a
            // query on one column rather than on the history.
            $table->timestamp('won_at')->nullable();
            $table->timestamp('lost_at')->nullable();
            $table->string('lost_reason')->nullable();
            // Days in the current stage, without reading the history.
            $table->timestamp('stage_changed_at')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['pipeline_id', 'stage_id']);
            $table->index(['assigned_admin_id', 'created_at']);
        });

        // One row per stage change, the shape of appointment_status_history:
        // labels copied, so renaming a stage does not rewrite the past.
        $schema->create('deal_stage_history', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('deal_id')->constrained('deals');
            $table->string('from_stage_id', 36)->nullable();
            $table->string('to_stage_id', 36);
            $table->string('from_label', 120)->nullable();
            $table->string('to_label', 120);
            $table->string('changed_by_admin_id', 36)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['deal_id', 'created_at']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        $schema->dropIfExists('deal_stage_history');
        $schema->dropIfExists('deals');
    }
};
