<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The tenant's copy of `agent_profiles.is_panel_helper`, written by
 * SyncAgentProfilesForTenantUseCase like the assistant's name and avatar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistants', function (Blueprint $table) {
            $table->boolean('is_panel_helper')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('assistants', function (Blueprint $table) {
            $table->dropColumn('is_panel_helper');
        });
    }
};
