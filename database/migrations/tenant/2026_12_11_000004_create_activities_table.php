<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The timeline of a relationship: every call, e-mail, meeting, note and
 * message with a contact, optionally about one of their deals.
 *
 * `kind` is fixed in code (call | email | meeting | note | message), not
 * tenant vocabulary: reports and rules read it. `message` is the customer
 * conversation (`docs/27` §5.5) — it lives here, in the tenant's database,
 * before and after the match, so nothing moves when a contact becomes a user.
 * Nothing sends one yet.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('activities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('contact_id')->constrained('contacts');
            $table->foreignUuid('deal_id')->nullable()->constrained('deals');
            $table->string('kind', 16);
            // in | out, for a call, an e-mail or a message; null for a note.
            $table->string('direction', 4)->nullable();
            $table->dateTime('occurred_at');
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->string('subject')->nullable();
            $table->text('body')->nullable();
            // "Left a voicemail", "Asked for a quote" — short, free text.
            $table->string('outcome')->nullable();
            // Who logged it. Null for a message the customer sent.
            $table->string('admin_id', 36)->nullable();
            // Where it was written: panel | platform | portal | import.
            $table->string('via', 16)->default('panel');
            $table->timestamps();

            $table->index(['contact_id', 'occurred_at']);
            $table->index(['deal_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('activities');
    }
};
