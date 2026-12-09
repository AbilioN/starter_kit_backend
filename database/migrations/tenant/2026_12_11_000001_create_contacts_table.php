<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contacts: anyone the business has a relationship with (root
 * `docs/27-contacts-deals-and-the-platform.md` §3–4).
 *
 * Not a user. A user is someone who may log in, and the owner decided that a
 * person becomes one only when they close a deal with this tenant. Before
 * that, and for everybody who never does, the tenant holds a contact.
 *
 * Generic on purpose: nothing here says "bride", "guest" or "venue". A
 * vertical adds what it needs as tenant-defined fields (`contacts` is a
 * custom-field host).
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('contacts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            // NOT unique: a family shares one address, and two contacts with
            // the same e-mail is a normal state. Duplicates are suggested to a
            // person, never merged by the code.
            $table->string('email')->nullable()->index();
            // Stored normalised (digits and a leading +), so a search for
            // "912 345 678" finds "+351912345678".
            $table->string('phone', 32)->nullable()->index();
            $table->string('organization')->nullable();
            $table->string('locale', 8)->nullable();

            // How the contact arrived: manual | import | platform | api.
            $table->string('source', 16)->default('manual');

            // The key that says this person came from the platform (§5.1): an
            // opaque id the platform minted. Unique, because one account is
            // one contact in a tenant. Nullable: a contact made after a phone
            // call has none until they accept an invitation.
            $table->string('platform_account_id', 64)->nullable()->unique();

            // Set at the match, when this contact becomes a user (§6.3). A
            // string, like every admin/user reference in this schema: keys
            // are UUIDs, and a bigint here is the `notifiable_id` bug again.
            $table->string('user_id', 36)->nullable()->unique();

            $table->string('assigned_admin_id', 36)->nullable();
            $table->string('created_by_admin_id', 36)->nullable();

            // When and how the person agreed to be contacted (GDPR). Written
            // by whoever creates the contact; the platform sends its own.
            $table->timestamp('consent_given_at')->nullable();
            $table->string('consent_source', 32)->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['assigned_admin_id', 'created_at']);
            $table->index('name');
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('contacts');
    }
};
