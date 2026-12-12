<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Anything a tenant books: a hall, a garden, a vehicle (root
 * `docs/28-spaces-availability-and-floor-plans.md` §3).
 *
 * A resource of kind `space` has a floor plan; an `item` books the same way
 * without one. The booking columns (unit, buffers, default hold) are here
 * from the start so that availability (§3.2) adds a table, not a migration
 * on this one. Retired, never deleted: layouts and, later, bookings hold
 * foreign keys to it.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('resources', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 120);
            $table->string('kind', 16)->default('space');
            $table->text('description')->nullable();
            // `day` books from local midnight to midnight (a wedding);
            // `range` books any interval (a meeting room).
            $table->string('booking_unit', 8)->default('day');
            $table->unsignedInteger('buffer_before_minutes')->default(0);
            $table->unsignedInteger('buffer_after_minutes')->default(0);
            $table->unsignedSmallInteger('default_hold_days')->default(7);
            // Computed from the structure on save (§7.1), never typed.
            $table->decimal('area_m2', 10, 2)->nullable();
            // 0 until the room's shell is first drawn.
            $table->unsignedInteger('structure_version')->default(0);
            $table->unsignedInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'position']);
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('resources');
    }
};
