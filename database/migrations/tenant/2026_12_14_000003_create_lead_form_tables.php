<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lead intake (root docs/35 §2): forms a tenant puts on its own website, and
 * one row per lead a form brought in.
 *
 * `public_key` is the only thing in the public address. It is separate from
 * the id so that regenerating it kills an old link without touching the
 * form's history.
 *
 * A submission keeps the consent sentence the person ticked, word for word,
 * and never an IP address: the address is used only for the rate limit, in
 * the cache.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('lead_forms', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('public_key', 32)->unique();
            $table->string('name', 120);
            $table->string('locale', 8);
            $table->boolean('is_active')->default(true);
            // Null: the default pipeline when the lead arrives.
            $table->string('pipeline_id', 36)->nullable();
            $table->string('assigned_admin_id', 36)->nullable();
            $table->boolean('notify_by_email')->default(true);
            $table->json('fields');
            $table->json('texts');
            $table->string('redirect_url', 500)->nullable();
            $table->string('created_by_admin_id', 36)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::connection($this->getConnection())->create('lead_submissions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('lead_form_id', 36);
            $table->string('contact_id', 36);
            $table->string('deal_id', 36);
            // sha1 of form, e-mail, phone and message: the same lead sent
            // twice within minutes (a double click, a refresh) is one lead.
            $table->char('fingerprint', 40);
            $table->string('page_url', 500)->nullable();
            $table->json('utm')->nullable();
            $table->text('consent_text')->nullable();
            $table->dateTime('created_at');

            $table->index(['lead_form_id', 'created_at']);
            $table->index(['fingerprint', 'created_at']);
            $table->index('deal_id');
            $table->index('contact_id');
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('lead_submissions');
        Schema::connection($this->getConnection())->dropIfExists('lead_forms');
    }
};
