<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Saved filters (CRM roadmap 2.2).
 *
 * "Cheap to build, and it is what stops people rebuilding the same filter
 * forty times a day." A preset is a screen's query parameters under a name —
 * "Today's no-shows", "My team" — kept for one admin, or published as a
 * button for everyone.
 *
 * `filters` is the query, not a cache of its results: applying a preset runs
 * it again, through the same validation and the same row and column rules as
 * a filter typed by hand. A preset can therefore never show anybody more
 * than they could have asked for themselves.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('filter_presets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Which screen's parameters these are: `agenda` today. A key into
            // FilterPresetScreens, never a route or a class name.
            $table->string('screen', 32);
            $table->string('name', 80);
            $table->json('filters');
            // Published to everyone who can open the screen, or kept for the
            // person who saved it.
            $table->boolean('is_shared')->default(false);
            // A string, like `appointments.created_by_admin_id`: admins have
            // UUID keys, and a bigint here is the `notifiable_id` bug again —
            // invisible on SQLite, every insert refused by MySQL.
            $table->string('created_by_admin_id', 36);
            $table->timestamps();

            $table->index(['screen', 'is_shared']);
            $table->index(['created_by_admin_id', 'screen']);
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('filter_presets');
    }
};
