<?php

use App\Application\Reminders\ReminderSettings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The reminder settings (root docs/33 §4), edited in Settings > Reminders:
 * one JSON object, every reminder switched on with its default lead time.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $settings = DB::connection('tenant')->table('settings');

        if ($settings->where('key', ReminderSettings::KEY)->exists()) {
            return;
        }

        $now = now();

        DB::connection('tenant')->table('settings')->insert([
            'id' => (string) Str::uuid(),
            'key' => ReminderSettings::KEY,
            'value' => json_encode(ReminderSettings::DEFAULTS),
            'type' => 'json',
            'group' => 'reminders',
            'label' => 'Reminders',
            'description' => 'Which reminders go to customers and staff, and how long before.',
            'is_public' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        DB::connection('tenant')->table('settings')->where('key', ReminderSettings::KEY)->delete();
    }
};
