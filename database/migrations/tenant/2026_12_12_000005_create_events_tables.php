<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Events on a space: the booking that takes the date, its own copy of a
 * layout, the people seated in it, and seats sold one by one (root
 * `docs/28` §3, §6, §9 and §14).
 *
 * - `resource_bookings` is the date. A booking belongs to a deal (a wedding)
 *   or to nobody — the tenant's own event (a show). The same date is never
 *   sold twice: the check locks the resource's row and reads every booking,
 *   whoever owns it. A `held` booking blocks only while `hold_expires_at` is
 *   in the future, whatever the scheduler did.
 * - `event_plans` is the booking's own copy of a layout. Its document lives
 *   in `plan_documents` (owner_type `event`), never in this row and never in
 *   the audit log. The counts (`guest_count`, `seated_count`, `sold_count`)
 *   are what the audit log records of guests: third parties' names are not
 *   copied into an immutable table.
 * - `seat_assignments` is the one row per occupied seat, whatever occupies
 *   it: a guest, a sale, or a sale with its holder named. The unique index
 *   on (`event_plan_id`, `seat_id`) is the backstop of "never sold twice".
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->create('resource_bookings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('resource_id')->constrained('resources');
            $table->foreignUuid('deal_id')->nullable()->constrained('deals');
            $table->string('title', 160)->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('state', 12)->default('held'); // held | confirmed | released
            $table->dateTime('hold_expires_at')->nullable();
            $table->uuid('created_by_admin_id')->nullable();
            $table->dateTime('released_at')->nullable();
            $table->string('release_reason', 16)->nullable(); // expired | lost | deleted | manual
            $table->timestamps();

            $table->index(['resource_id', 'starts_at', 'ends_at']);
            $table->index('deal_id');
        });

        $schema->create('event_plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('booking_id')->unique()->constrained('resource_bookings');
            $table->uuid('source_layout_id')->nullable();
            $table->unsignedInteger('source_layout_version')->nullable();
            $table->unsignedInteger('current_version')->default(0);
            $table->unsignedInteger('structure_version')->default(0);
            $table->unsignedInteger('capacity_seated')->default(0);
            $table->unsignedInteger('capacity_standing')->default(0);
            $table->decimal('extras_total', 12, 2)->default(0);
            $table->boolean('sells_seats')->default(false);
            $table->string('currency', 3)->nullable();
            $table->unsignedInteger('guest_count')->default(0);
            $table->unsignedInteger('seated_count')->default(0);
            $table->unsignedInteger('sold_count')->default(0);
            $table->timestamps();
        });

        $schema->create('event_seat_prices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('event_plan_id')->constrained('event_plans');
            $table->string('section', 40)->default(''); // '' is the default price
            $table->decimal('price', 10, 2);
            $table->timestamps();

            $table->unique(['event_plan_id', 'section']);
        });

        $schema->create('seat_sales', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('event_plan_id')->constrained('event_plans');
            $table->foreignUuid('contact_id')->constrained('contacts');
            $table->unsignedInteger('seat_count');
            $table->decimal('total', 12, 2);
            $table->string('currency', 3)->nullable();
            $table->string('payment_state', 12)->default('pending'); // pending | paid | cancelled
            $table->dateTime('paid_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('note', 500)->nullable();
            $table->uuid('created_by_admin_id')->nullable();
            $table->timestamps();

            $table->index(['event_plan_id', 'payment_state']);
            $table->index('contact_id');
        });

        $schema->create('seat_sale_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('sale_id')->constrained('seat_sales');
            $table->string('seat_id', 50);
            // Copied when sold: renaming a section or a seat later never
            // rewrites what was sold, or at what price.
            $table->string('seat_label', 60)->nullable();
            $table->string('section', 40)->default('');
            $table->decimal('price', 10, 2);
            $table->timestamp('created_at')->nullable();
        });

        $schema->create('event_guests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('event_plan_id')->constrained('event_plans');
            $table->string('name', 120);
            $table->string('group_label', 80)->nullable();
            $table->text('tags')->nullable();
            // Health data (GDPR special category): encrypted, left out of
            // exports, shown only to whoever may edit the event (§9).
            $table->text('allergy_note')->nullable();
            $table->string('rsvp', 8)->default('pending'); // pending | yes | no
            $table->uuid('contact_id')->nullable();
            $table->string('created_via', 8)->default('panel');
            $table->timestamps();

            $table->index('event_plan_id');
        });

        $schema->create('seat_assignments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('event_plan_id')->constrained('event_plans');
            $table->string('seat_id', 50);
            $table->foreignUuid('guest_id')->nullable()->constrained('event_guests');
            $table->foreignUuid('sale_id')->nullable()->constrained('seat_sales');
            $table->timestamps();

            $table->unique(['event_plan_id', 'seat_id']);
            $table->unique(['event_plan_id', 'guest_id']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        $schema->dropIfExists('seat_assignments');
        $schema->dropIfExists('event_guests');
        $schema->dropIfExists('seat_sale_lines');
        $schema->dropIfExists('seat_sales');
        $schema->dropIfExists('event_seat_prices');
        $schema->dropIfExists('event_plans');
        $schema->dropIfExists('resource_bookings');
    }
};
