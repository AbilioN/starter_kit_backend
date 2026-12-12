<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Menus in several languages (root docs/31 §2.1): the catalogue's text
 * becomes per-language maps, the shape `plan_element_types.labels` uses.
 *
 * - `menus.name`, `menus.description` → `names`, `descriptions`
 * - `menu_groups.name` → `names`
 * - `menu_options.name`, `menu_options.description` → `names`, `descriptions`
 *
 * Every existing text moves under the tenant's `locales.default` — the
 * language the tenant wrote it in, as far as anything knows — and the old
 * columns go. Row by row, through the query builder: a schema change, not a
 * person's edit, so it writes nothing to the audit log.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    /** @var array<string, array<string, string>> table => [old column => new column] */
    private const COLUMNS = [
        'menus' => ['name' => 'names', 'description' => 'descriptions'],
        'menu_groups' => ['name' => 'names'],
        'menu_options' => ['name' => 'names', 'description' => 'descriptions'],
    ];

    public function up(): void
    {
        $db = DB::connection($this->getConnection());
        $schema = Schema::connection($this->getConnection());
        $locale = $this->tenantDefault($db);

        foreach (self::COLUMNS as $table => $columns) {
            $schema->table($table, function (Blueprint $t) use ($columns) {
                foreach ($columns as $new) {
                    $t->json($new)->nullable();
                }
            });

            $db->table($table)->orderBy('id')->chunk(200, function ($rows) use ($db, $table, $columns, $locale) {
                foreach ($rows as $row) {
                    $values = [];

                    foreach ($columns as $old => $new) {
                        $text = is_string($row->{$old}) ? trim($row->{$old}) : '';
                        $values[$new] = $text === '' ? null : json_encode([$locale => $text], JSON_UNESCAPED_UNICODE);
                    }

                    $db->table($table)->where('id', $row->id)->update($values);
                }
            });

            $schema->table($table, function (Blueprint $t) use ($columns) {
                $t->dropColumn(array_keys($columns));
            });
        }
    }

    public function down(): void
    {
        $db = DB::connection($this->getConnection());
        $schema = Schema::connection($this->getConnection());
        $locale = $this->tenantDefault($db);

        foreach (self::COLUMNS as $table => $columns) {
            $schema->table($table, function (Blueprint $t) use ($columns, $table) {
                foreach (array_keys($columns) as $old) {
                    $old === 'name'
                        ? $t->string('name', $table === 'menu_options' ? 160 : 120)->default('')
                        : $t->text($old)->nullable();
                }
            });

            $db->table($table)->orderBy('id')->chunk(200, function ($rows) use ($db, $table, $columns, $locale) {
                foreach ($rows as $row) {
                    $values = [];

                    foreach ($columns as $old => $new) {
                        $map = json_decode((string) $row->{$new}, true);
                        $map = is_array($map) ? array_filter($map, fn ($v) => is_string($v) && trim($v) !== '') : [];
                        $text = $map[$locale] ?? (reset($map) ?: null);
                        $values[$old] = $old === 'name' ? (string) $text : $text;
                    }

                    $db->table($table)->where('id', $row->id)->update($values);
                }
            });

            $schema->table($table, function (Blueprint $t) use ($columns) {
                $t->dropColumn(array_values($columns));
            });
        }
    }

    /**
     * The tenant's default language, as TenantLocales::default() reads it:
     * the setting, else the app's locale, bounded by what the product ships.
     */
    private function tenantDefault(Connection $db): string
    {
        $available = (array) config('app.available_locales', ['en']);
        $raw = $db->getSchemaBuilder()->hasTable('settings')
            ? $db->table('settings')->where('key', 'locales.default')->value('value')
            : null;

        // A value written by hand through a json-typed setting arrives quoted.
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $value = is_string($decoded) ? $decoded : $raw;
        $default = is_string($value) && trim($value) !== '' ? trim($value) : (string) config('app.locale', 'en');

        return in_array($default, $available, true) ? $default : (string) config('app.fallback_locale', 'en');
    }
};
