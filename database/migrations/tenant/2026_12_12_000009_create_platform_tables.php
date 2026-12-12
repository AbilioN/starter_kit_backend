<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What this tenant tells the platform, and what it already answered it
 * (root docs/29 §5.2, §5.3, §5.6).
 *
 * - `platform_outbox`: one row per event for the platform, written in the
 *   SAME transaction as the change it announces, so a change can never be
 *   committed and its webhook lost. `id` is the event id the platform
 *   deduplicates by. A row is done when `sent_at` is set: delivered (2xx) or
 *   refused for good (a 4xx other than 408/429, kept in `last_error`).
 * - `platform_idempotency`: the first answer to each Idempotency-Key, kept
 *   24 hours, so a retried inquiry never opens a second deal. The response is
 *   `text`, not `json`: it is replayed byte for byte, never queried.
 * - `platform_profile`: the business's public profile for the directory. One
 *   row. Logo and colour are not here; they come from the tenant's theme.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->create('platform_outbox', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type', 64);
            $table->json('payload');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->text('last_error')->nullable();

            $table->index(['sent_at', 'next_attempt_at']);
            $table->index(['type', 'created_at']);
        });

        $schema->create('platform_idempotency', function (Blueprint $table) {
            $table->string('key', 191)->primary();
            $table->text('response');
            $table->unsignedSmallInteger('status');
            $table->timestamp('created_at')->nullable()->index();
        });

        $schema->create('platform_profile', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->boolean('listed')->default(false);
            $table->string('name', 120)->nullable();
            // Free text chosen from suggestions in the panel: no vertical word
            // is a column value the code depends on.
            $table->string('kind', 64)->nullable();
            $table->text('description')->nullable();
            $table->string('city', 120)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->string('updated_by_admin_id', 36)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->dropIfExists('platform_profile');
        $schema->dropIfExists('platform_idempotency');
        $schema->dropIfExists('platform_outbox');
    }
};
