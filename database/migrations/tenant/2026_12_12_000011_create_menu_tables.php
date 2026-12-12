<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Menus (root docs/30 §4): the tenant's catalogue, and each event's choice.
 *
 * - `menus` → `menu_groups` → `menu_options` is a choice catalogue in the
 *   tenant's own words: a menu, its courses, their dishes. Retired
 *   (`is_active = false`), never deleted, because a selection points at them.
 * - `event_menus` is one event's selection and its lifecycle (draft →
 *   submitted → approved), versioned like a plan.
 * - `event_menu_choices` are the options picked, per group.
 * - `event_guest_choices` is a guest's dish in a `per_guest` group, only
 *   when a person set it — otherwise the dish is a suggestion computed on
 *   read. Guests' data, so never audited; it goes with the guest.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->create('menus', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->string('photo_path', 255)->nullable();
            $table->decimal('price_per_person', 10, 2)->nullable();
            $table->boolean('for_children')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'position']);
        });

        $schema->create('menu_groups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('menu_id')->constrained('menus');
            $table->string('name', 120);
            $table->unsignedInteger('min_choices')->default(0);
            $table->unsignedInteger('max_choices')->default(1);
            $table->boolean('per_guest')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index(['menu_id', 'position']);
        });

        $schema->create('menu_options', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('group_id')->constrained('menu_groups');
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->json('tags')->nullable();
            $table->json('allergens')->nullable();
            $table->decimal('extra_price', 10, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index(['group_id', 'position']);
        });

        $schema->create('event_menus', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('booking_id')->unique()->constrained('resource_bookings');
            $table->json('offered_menu_ids')->nullable();
            $table->dateTime('closes_at')->nullable();
            $table->uuid('menu_id')->nullable();
            $table->uuid('child_menu_id')->nullable();
            $table->string('state', 10)->default('draft'); // draft | submitted | approved
            $table->unsignedInteger('version')->default(0);
            $table->dateTime('submitted_at')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->uuid('approved_by_admin_id')->nullable();
            $table->timestamps();
        });

        $schema->create('event_menu_choices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('event_menu_id')->constrained('event_menus')->cascadeOnDelete();
            $table->uuid('group_id');
            $table->uuid('option_id');
            $table->timestamps();

            $table->unique(['event_menu_id', 'option_id']);
            $table->index(['event_menu_id', 'group_id']);
        });

        $schema->create('event_guest_choices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('guest_id')->constrained('event_guests')->cascadeOnDelete();
            $table->uuid('group_id');
            $table->uuid('option_id');
            $table->timestamps();

            $table->unique(['guest_id', 'group_id']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->dropIfExists('event_guest_choices');
        $schema->dropIfExists('event_menu_choices');
        $schema->dropIfExists('event_menus');
        $schema->dropIfExists('menu_options');
        $schema->dropIfExists('menu_groups');
        $schema->dropIfExists('menus');
    }
};
