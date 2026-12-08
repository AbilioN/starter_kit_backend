<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the AI proposed to write, waiting for a person to confirm it.
 *
 * A writing tool never writes. It validates what the model asked for, resolves
 * the names it used (a role, a type, an admin) and stores the result here; the
 * panel draws it as a card under the AI's reply, and only a click on that card
 * performs the write — as the person, with their permissions checked again.
 *
 * `openai_request_id` ties the proposal to the AI turn that made it, which is
 * how the reply message finds the cards it must carry. `arguments` is what was
 * proposed after normalisation, never anything secret: a new admin's password
 * is typed into the card and sent only with the confirmation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_actions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('chat_id', 36)->index();
            $table->string('openai_request_id', 64)->nullable()->index();
            $table->string('actor_id', 36);
            $table->string('tool', 64);
            $table->json('arguments');
            $table->json('summary');
            // pending → confirmed | cancelled | failed | expired
            $table->string('status', 16)->default('pending');
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['actor_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_actions');
    }
};
