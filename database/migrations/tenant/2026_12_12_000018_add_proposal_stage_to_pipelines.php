<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a deal goes when its proposal is accepted (root docs/32 §4.4). Null
 * means "the first stage that grants the portal, else the first won stage,
 * else stay"; ProposalStages resolves it.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        Schema::connection($this->getConnection())->table('pipelines', function (Blueprint $table) {
            $table->uuid('proposal_accepted_stage_id')->nullable()->after('portal_modules');
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->table('pipelines', function (Blueprint $table) {
            $table->dropColumn('proposal_accepted_stage_id');
        });
    }
};
