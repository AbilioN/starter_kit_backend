<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which portal functions a client gets (root docs/30 §3.2).
 *
 * - `pipelines.portal_modules`: the default for every event of a deal in
 *   this pipeline. Null means the product's defaults (guests and seating on,
 *   menu off, the menu closing 30 days before), so every existing pipeline
 *   keeps behaving as docs/29 built it.
 * - `resource_bookings.portal_modules`: this event's override, any subset of
 *   the same keys. A key present here wins; null means "as the pipeline".
 *
 * Both are read only through App\Application\Portal\PortalModules.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->table('pipelines', function (Blueprint $table) {
            $table->json('portal_modules')->nullable();
        });

        $schema->table('resource_bookings', function (Blueprint $table) {
            $table->json('portal_modules')->nullable();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->table('pipelines', fn (Blueprint $table) => $table->dropColumn('portal_modules'));
        $schema->table('resource_bookings', fn (Blueprint $table) => $table->dropColumn('portal_modules'));
    }
};
