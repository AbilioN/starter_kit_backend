<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The customer portal (root docs/29 §5.4, §5.5).
 *
 * - `contacts.portal_invited_at`: the last time an invitation was requested
 *   for this contact. The match writes one by itself only when this is null,
 *   so moving a deal back and forth never mails the person twice.
 * - `contacts.portal_ended_at`: access ended on purpose. The user row stays
 *   (it holds history); the portal refuses them while this is set.
 * - `resources.customer_can_rearrange`: an adaptable space. A client may move,
 *   add and remove furniture in their own event's plan — never the space's
 *   structure or its layouts.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->table('contacts', function (Blueprint $table) {
            $table->timestamp('portal_invited_at')->nullable();
            $table->timestamp('portal_ended_at')->nullable();
        });

        $schema->table('resources', function (Blueprint $table) {
            $table->boolean('customer_can_rearrange')->default(false);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->table('resources', function (Blueprint $table) {
            $table->dropColumn('customer_can_rearrange');
        });

        $schema->table('contacts', function (Blueprint $table) {
            $table->dropColumn(['portal_invited_at', 'portal_ended_at']);
        });
    }
};
