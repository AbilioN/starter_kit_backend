<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Photos per dish (root docs/31 §3): up to six per option, in an order the
 * tenant sets, on the public disk like the menu's cover. A retired dish
 * keeps them; deleting a photo deletes its file.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('menu_option_photos', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('option_id')->constrained('menu_options');
            $table->string('path', 255);
            $table->unsignedInteger('position')->default(0);
            $table->timestamp('created_at')->nullable();

            $table->index(['option_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('menu_option_photos');
    }
};
