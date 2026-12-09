<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The currency a deal's value is in when the deal names none (ISO 4217).
 *
 * A setting rather than a constant: the first market in view is Portugal,
 * but nothing in the core may assume it. EUR is only the starting value.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $settings = DB::connection('tenant')->table('settings');

        if ($settings->where('key', 'crm.currency')->exists()) {
            return;
        }

        $settings->insert([
            'id' => (string) Str::uuid(),
            'key' => 'crm.currency',
            'value' => 'EUR',
            'type' => 'string',
            'group' => 'general',
            'label' => 'Currency',
            'description' => 'The currency deal values are in when a deal does not name another (ISO 4217: EUR, BRL, USD…).',
            'is_public' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::connection('tenant')->table('settings')->where('key', 'crm.currency')->delete();
    }
};
