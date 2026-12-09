<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Import and export (CRM roadmap Phase 3).
 *
 * `data_import_lines` is what makes an import undoable and a retried chunk
 * harmless: one row per spreadsheet line per run, unique on the three, so a
 * line is created at most once and undo knows exactly which records came
 * from which file.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        Schema::create('data_imports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('host', 32);
            // analysing → mapping → validating → validated → importing →
            // completed → undoing → undone; or failed / expired.
            $table->string('state', 16)->index();
            $table->string('original_name');
            $table->string('format', 8);
            // Relative to the data-transfer disk. Null once the files are gone.
            $table->string('source_path')->nullable();
            $table->string('working_path')->nullable();
            $table->unsignedInteger('total_rows')->nullable();
            $table->json('columns')->nullable();
            $table->json('sample')->nullable();
            $table->json('mapping')->nullable();
            $table->json('options')->nullable();
            // Changes on every dry run and every run; a chunk carrying an
            // older token stops instead of writing into the new one.
            $table->uuid('run_token')->nullable();
            $table->unsignedInteger('processed_rows')->default(0);
            $table->unsignedInteger('valid_count')->nullable();
            $table->unsignedInteger('error_count')->nullable();
            $table->unsignedInteger('created_count')->nullable();
            $table->json('warnings')->nullable();
            $table->json('undo_summary')->nullable();
            $table->text('error_message')->nullable();
            $table->uuid('created_by_admin_id');
            $table->uuid('undone_by_admin_id')->nullable();
            // The GodAdmin operator, when this was started in a support
            // session — so the trail never says the tenant's admin did it.
            $table->string('impersonated_by')->nullable();
            $table->timestamp('validated_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();

            $table->index('created_at');
        });

        Schema::create('data_import_lines', function (Blueprint $table) {
            $table->id();
            $table->uuid('import_id');
            // 'dry' or 'real'. A dry run's lines are replaced by the next one.
            $table->string('run', 8);
            // The row number the person sees in their spreadsheet.
            $table->unsignedInteger('line');
            // valid · error (dry) — created · error · removed · kept · gone (real)
            $table->string('status', 16);
            // What makes two lines the same record (a user's e-mail), so a
            // file that lists someone twice is caught by the dry run.
            $table->string('match_key', 191)->nullable();
            $table->string('record_id', 36)->nullable();
            $table->json('errors')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['import_id', 'run', 'line']);
            $table->index(['import_id', 'run', 'status']);
            $table->index(['import_id', 'run', 'match_key']);
        });

        Schema::create('data_exports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('host', 32);
            // queued → building → ready → expired; or failed.
            $table->string('state', 16)->index();
            $table->string('format', 8);
            $table->json('columns');
            $table->json('filters')->nullable();
            $table->string('file_name');
            $table->string('working_path')->nullable();
            $table->string('file_path')->nullable();
            $table->unsignedInteger('row_count')->nullable();
            // Rows matching the filters that this person may not read, and
            // that were therefore left out.
            $table->unsignedInteger('withheld_count')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('sha256', 64)->nullable();
            // Keyset cursor for the chunk chain: [sort value, id].
            $table->json('cursor')->nullable();
            $table->text('error_message')->nullable();
            $table->uuid('created_by_admin_id')->index();
            $table->string('impersonated_by')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('download_count')->default(0);
            $table->timestamp('last_downloaded_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_exports');
        Schema::dropIfExists('data_import_lines');
        Schema::dropIfExists('data_imports');
    }
};
