<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Floor plans: the element catalogue, the versioned document store and the
 * named furniture arrangements of a space (root `docs/28` §4–§6).
 *
 * Two rules shape these columns:
 *  - **No query ever looks inside a plan.** `document` and `summary` are
 *    `longText`/`text`, not `json`, so a JSON function cannot creep into a
 *    list query — JSON functions differ between SQLite (the suite) and MySQL
 *    (production). Whatever a list or filter needs is computed on save into
 *    a real column (`capacity_seated`, `area_m2`, …).
 *  - **The catalogue is data, never DDL.** A tenant-defined element type is
 *    a row; nothing here resembles `cf_<n>`.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->create('plan_element_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // What a document's `type` names. Never renamed once used: old
            // plans keep pointing at it.
            $table->string('key', 40)->unique();
            $table->text('labels'); // {"en": "...", "pt": "...", ...}
            $table->string('category', 16);
            $table->string('kind', 16);
            $table->string('layer', 16);
            $table->unsignedInteger('default_w');
            $table->unsignedInteger('default_h');
            $table->text('seat_rule')->nullable();
            $table->text('style')->nullable();
            $table->text('icon')->nullable();
            // Kind-specific starting values copied into a new element: a wall's
            // `thickness`, a door's `angle`/`leaves`, a zone's density.
            $table->text('defaults')->nullable();
            // A priced extra (docs/28 §14): tenant data, null in the base catalogue.
            $table->decimal('unit_price', 10, 2)->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        $schema->create('plan_documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('owner_type', 16); // structure | layout | event
            $table->uuid('owner_id');
            $table->unsignedInteger('version');
            $table->unsignedSmallInteger('schema')->default(1);
            $table->longText('document');
            $table->text('summary');
            $table->uuid('created_by_admin_id')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['owner_type', 'owner_id', 'version']);
        });

        $schema->create('space_layouts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('resource_id')->constrained('resources');
            $table->string('name', 120);
            $table->unsignedInteger('current_version')->default(0);
            // The shell this arrangement was last checked against; behind the
            // resource's means "the room changed, review it" (§6).
            $table->unsignedInteger('structure_version')->default(0);
            $table->unsignedInteger('capacity_seated')->default(0);
            $table->unsignedInteger('capacity_standing')->default(0);
            $table->unsignedInteger('element_count')->default(0);
            $table->decimal('extras_total', 12, 2)->default(0);
            $table->unsignedInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['resource_id', 'is_active']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        $schema->dropIfExists('space_layouts');
        $schema->dropIfExists('plan_documents');
        $schema->dropIfExists('plan_element_types');
    }
};
