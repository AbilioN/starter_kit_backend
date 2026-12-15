<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Pipelines and their stages: the tenant's own words for how a deal moves.
 *
 * Several per tenant (decided 2026-12-09): a venue may run "Weddings" and
 * "Corporate events" side by side, each with its own stages. Like the
 * agenda's types and statuses, these rows are retired, never deleted — deals
 * hold a real foreign key to them.
 *
 * A stage carries two flags the CODE reads and the TENANT sets, the same
 * pattern as `appointment_statuses.counts_as_confirmed`:
 *  - `outcome`: open | won | lost — what reaching it means for the deal;
 *  - `grants_portal`: reaching it is the match, when the contact becomes a
 *    user with a portal (`docs/27` §6.3). Stored now, acted on in Step 3.
 *
 * Every tenant starts with one neutral pipeline, so a deal can be created on
 * day one. It is inserted here rather than by a seeder because provisioning
 * runs every migration, and so does the e2e reset: one path, nothing to keep
 * in step. The tenant renames it, or a vertical's configuration pack
 * replaces it.
 *
 * Its names come from `lang/<locale>/crm.php` (`default_pipeline`), read in
 * whatever locale is current when this runs. Provisioning sets the tenant's
 * language around the migrations, so a Portuguese tenant starts with
 * "Vendas: Novo, Contactado…". Changed 2026-12-15; tenants provisioned
 * before that keep the English names they were given.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    /** Keys into crm.default_pipeline.stages, in board order. */
    private const DEFAULT_STAGES = [
        ['key' => 'new', 'color' => '#6B7280', 'outcome' => 'open'],
        ['key' => 'contacted', 'color' => '#2563EB', 'outcome' => 'open'],
        ['key' => 'proposal', 'color' => '#7C3AED', 'outcome' => 'open'],
        ['key' => 'won', 'color' => '#059669', 'outcome' => 'won'],
        ['key' => 'lost', 'color' => '#DC2626', 'outcome' => 'lost'],
    ];

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());

        $schema->create('pipelines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 120);
            $table->unsignedInteger('position')->default(0);
            // The pipeline a deal lands in when nothing says otherwise — an
            // inquiry from the platform, an import with no pipeline column.
            // Exactly one is the default; SavePipelineUseCase keeps it so.
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $schema->create('pipeline_stages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('pipeline_id')->constrained('pipelines');
            $table->string('name', 120);
            $table->unsignedInteger('position')->default(0);
            $table->string('color', 16)->nullable();
            $table->string('outcome', 8)->default('open');
            $table->boolean('grants_portal')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['pipeline_id', 'position']);
        });

        $db = DB::connection($this->getConnection());
        $now = now();
        $pipelineId = (string) Str::uuid();

        $db->table('pipelines')->insert([
            'id' => $pipelineId,
            'name' => __('crm.default_pipeline.name'),
            'position' => 1,
            'is_default' => true,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach (self::DEFAULT_STAGES as $i => $stage) {
            $db->table('pipeline_stages')->insert([
                'id' => (string) Str::uuid(),
                'pipeline_id' => $pipelineId,
                'name' => __('crm.default_pipeline.stages.'.$stage['key']),
                'color' => $stage['color'],
                'outcome' => $stage['outcome'],
                'position' => $i + 1,
                'grants_portal' => false,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        $schema->dropIfExists('pipeline_stages');
        $schema->dropIfExists('pipelines');
    }
};
