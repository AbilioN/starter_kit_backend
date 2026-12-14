<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The reminders ledger (root docs/33 §3): one row per reminder sent, unique
 * per (kind, subject, occurrence). The unique index is what keeps a reminder
 * from going out twice when two runs overlap.
 *
 * It holds no address and no text: only who was told about what, and when.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('reminder_deliveries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('kind', 40);
            $table->uuid('subject_id');
            $table->string('occurrence', 40);
            $table->string('recipient_type', 16); // contact | admin
            $table->uuid('recipient_id')->nullable();
            $table->dateTime('created_at');

            $table->unique(['kind', 'subject_id', 'occurrence']);
            $table->index('subject_id');
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('reminder_deliveries');
    }
};
