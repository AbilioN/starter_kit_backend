<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Simulated payments on an event (root docs/31 §4.1).
 *
 * - `payment_charges`: what the client owes for one event — a deposit,
 *   instalments, the balance — each with an amount and a due date. Never
 *   deleted: a pending one is cancelled. Audited.
 * - `payment_attempts`: every try to pay one, from the portal (simulated) or
 *   marked by hand by staff. Append-only — never updated, never deleted —
 *   because it is the trail.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->create('payment_charges', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('booking_id')->constrained('resource_bookings');
            $table->string('description', 160);
            $table->decimal('amount', 12, 2);
            $table->string('currency', 3);
            $table->date('due_on')->nullable();
            $table->string('state', 10)->default('pending'); // pending | paid | cancelled
            $table->dateTime('paid_at')->nullable();
            $table->string('paid_via', 10)->nullable(); // portal | manual
            $table->string('reference', 120)->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->uuid('created_by_admin_id')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['booking_id', 'position']);
        });

        $schema->create('payment_attempts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('charge_id')->constrained('payment_charges');
            $table->string('provider', 20); // simulated | manual
            $table->string('outcome', 10); // succeeded | declined
            $table->string('reference', 120)->nullable();
            $table->decimal('amount', 12, 2);
            $table->string('by', 10); // client | admin
            $table->uuid('actor_id')->nullable();
            // Microseconds: a decline and the success right after it must
            // read in the order they happened.
            $table->timestamp('created_at', 6)->nullable();

            $table->index(['charge_id', 'created_at']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->dropIfExists('payment_attempts');
        $schema->dropIfExists('payment_charges');
    }
};
