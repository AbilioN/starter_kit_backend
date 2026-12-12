<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proposals and contracts (root docs/32 §2): one document is both. Accepting
 * it is signing it.
 *
 * - `proposals`: a deal's offer, versioned under one number. Audited. Only a
 *   draft is edited; a sent one changes through a new version.
 * - `proposal_lines`: what it charges for. A draft's lines are replaced
 *   whole on every save, so nothing refers to them by id.
 * - `proposal_acceptances`: the evidence of a signature. Append-only, one
 *   per proposal, never updated or deleted.
 * - `proposal_sequences`: the per-year counter behind the numbers, read
 *   under a row lock so two proposals never share one.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->create('proposals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('deal_id')->constrained('deals');
            $table->string('number', 40);
            $table->unsignedInteger('version')->default(1);
            $table->string('title', 160);
            $table->string('state', 10)->default('draft'); // draft | sent | accepted | declined | withdrawn
            $table->string('locale', 5)->nullable();
            $table->string('currency', 3);
            $table->date('valid_until');
            $table->foreignUuid('resource_id')->nullable()->constrained('resources');
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->foreignUuid('booking_id')->nullable()->constrained('resource_bookings');
            $table->unsignedInteger('guests_estimate')->nullable();
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('discount_total', 12, 2)->default(0);
            $table->decimal('tax_rate', 5, 2)->nullable();
            $table->decimal('tax_total', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
            $table->json('payment_terms')->nullable();
            $table->text('terms')->nullable();
            $table->uuid('pdf_file_id')->nullable();
            $table->string('pdf_sha256', 64)->nullable();
            $table->uuid('signed_pdf_file_id')->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('accepted_at')->nullable();
            $table->dateTime('declined_at')->nullable();
            $table->string('decline_reason', 500)->nullable();
            $table->dateTime('withdrawn_at')->nullable();
            $table->uuid('created_by_admin_id')->nullable();
            $table->timestamps();

            // A number names every version of one proposal.
            $table->unique(['number', 'version']);
            $table->index(['deal_id', 'state']);
            $table->index(['state', 'created_at']);
        });

        $schema->create('proposal_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('proposal_id')->constrained('proposals')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->string('kind', 10); // space | menu | extra | custom | discount
            $table->string('ref', 64)->nullable();
            $table->string('description', 300);
            $table->decimal('quantity', 10, 2)->default(1);
            $table->boolean('per_guest')->default(false);
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
            $table->timestamps();

            $table->index(['proposal_id', 'position']);
        });

        $schema->create('proposal_acceptances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('proposal_id')->unique()->constrained('proposals');
            $table->string('signer_name', 160);
            $table->string('via', 10); // portal | staff
            $table->string('platform_account_id', 64)->nullable();
            $table->uuid('admin_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->string('document_sha256', 64);
            $table->timestamp('created_at', 6)->nullable();
        });

        $schema->create('proposal_sequences', function (Blueprint $table) {
            $table->unsignedSmallInteger('year')->primary();
            $table->unsignedInteger('last')->default(0);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->dropIfExists('proposal_sequences');
        $schema->dropIfExists('proposal_acceptances');
        $schema->dropIfExists('proposal_lines');
        $schema->dropIfExists('proposals');
    }
};
