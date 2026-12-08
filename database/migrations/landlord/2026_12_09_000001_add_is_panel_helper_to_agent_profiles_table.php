<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks the one agent profile the admin panel's top bar opens (the AI helper).
 *
 * A flag on the catalogue rather than a separate kind of agent: the helper is
 * an ordinary agent profile — its prompt, model, tools and plan assignment are
 * curated exactly like Aria's — that the panel happens to offer from the top
 * bar instead of from the chat widget's list.
 */
return new class extends Migration
{
    protected $connection = 'landlord';

    public function up(): void
    {
        Schema::connection('landlord')->table('agent_profiles', function (Blueprint $table) {
            $table->boolean('is_panel_helper')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::connection('landlord')->table('agent_profiles', function (Blueprint $table) {
            $table->dropColumn('is_panel_helper');
        });
    }
};
