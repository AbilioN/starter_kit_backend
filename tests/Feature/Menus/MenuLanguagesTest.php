<?php

namespace Tests\Feature\Menus;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

/**
 * Menus in several languages (root docs/31 §2): per-language maps, one
 * resolution rule for every reader, and on the portal the language the
 * client chose in the app first.
 */
class MenuLanguagesTest extends MenusTestCase
{
    private function tenantSpeaking(array $enabled, string $default): void
    {
        Setting::query()->whereIn('key', ['locales.enabled', 'locales.default'])->delete();
        Setting::create(['key' => 'locales.enabled', 'value' => json_encode($enabled), 'type' => 'array', 'group' => 'general', 'label' => 'Enabled Languages', 'is_public' => true]);
        Setting::create(['key' => 'locales.default', 'value' => $default, 'type' => 'string', 'group' => 'general', 'label' => 'Default Language', 'is_public' => true]);
        Cache::flush();
    }

    /** The real migration, run against a scratch database that still has the old columns. */
    public function test_the_migration_moves_existing_text_under_the_tenants_default_language(): void
    {
        config(['database.connections.menu_text_scratch' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        $db = DB::connection('menu_text_scratch');
        $schema = Schema::connection('menu_text_scratch');

        $schema->create('settings', function ($t) {
            $t->string('key');
            $t->text('value')->nullable();
        });
        $schema->create('menus', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name', 120);
            $t->text('description')->nullable();
        });
        $schema->create('menu_groups', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('menu_id');
            $t->string('name', 120);
        });
        $schema->create('menu_options', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('group_id');
            $t->string('name', 160);
            $t->text('description')->nullable();
        });

        $db->table('settings')->insert(['key' => 'locales.default', 'value' => 'pt']);
        $db->table('menus')->insert([['id' => 'm1', 'name' => 'Clássico', 'description' => 'O nosso menu.'], ['id' => 'm2', 'name' => 'Infantil', 'description' => '  ']]);
        $db->table('menu_groups')->insert(['id' => 'g1', 'menu_id' => 'm1', 'name' => 'Entradas']);
        $db->table('menu_options')->insert(['id' => 'o1', 'group_id' => 'g1', 'name' => 'Sopa de abóbora', 'description' => null]);

        $migration = require database_path('migrations/tenant/2026_12_12_000013_translate_menu_text.php');
        (new \ReflectionProperty($migration, 'connection'))->setValue($migration, 'menu_text_scratch');
        $migration->up();

        $this->assertFalse($schema->hasColumn('menus', 'name'));
        $this->assertFalse($schema->hasColumn('menu_options', 'description'));
        $this->assertSame(['pt' => 'Clássico'], json_decode($db->table('menus')->where('id', 'm1')->value('names'), true));
        $this->assertSame(['pt' => 'O nosso menu.'], json_decode($db->table('menus')->where('id', 'm1')->value('descriptions'), true));
        $this->assertNull($db->table('menus')->where('id', 'm2')->value('descriptions'), 'an empty description stays empty');
        $this->assertSame(['pt' => 'Entradas'], json_decode($db->table('menu_groups')->value('names'), true));
        $this->assertSame(['pt' => 'Sopa de abóbora'], json_decode($db->table('menu_options')->value('names'), true));

        // And back, for a rollback.
        $migration->down();
        $this->assertSame('Clássico', $db->table('menus')->where('id', 'm1')->value('name'));
        $this->assertFalse($schema->hasColumn('menus', 'names'));

        DB::purge('menu_text_scratch');
    }

    public function test_text_is_stored_in_any_product_language_and_the_admin_reads_maps_and_names(): void
    {
        // The tenant publishes in Portuguese only.
        $this->tenantSpeaking(['pt'], 'pt');
        $staff = $this->staff();

        $menu = $this->postJson('/api/admin/menus', [
            'names' => ['pt' => 'Clássico', 'en' => 'Classic', 'fr' => 'Classique'],
            'descriptions' => ['pt' => 'O nosso menu.', 'en' => ''],
            'groups' => [[
                'names' => ['en' => 'Starters'], 'min_choices' => 1, 'max_choices' => 1,
                'options' => [['names' => ['fr' => 'Soupe', 'es' => 'Sopa'], 'tags' => [], 'allergens' => []]],
            ]],
        ])->assertCreated()->json('data');

        // Stored beyond the enabled languages; empty ones dropped.
        $this->assertEquals(['pt' => 'Clássico', 'en' => 'Classic', 'fr' => 'Classique'], $menu['names']);
        $this->assertEquals(['pt' => 'O nosso menu.'], $menu['descriptions']);

        // Resolved: the reader's language (here the tenant's, pt), then the
        // tenant's default, then the first written in the product's order.
        $this->assertSame('Clássico', $menu['name']);
        $this->assertSame('Starters', $menu['groups'][0]['name']);
        $this->assertSame('Sopa', $menu['groups'][0]['options'][0]['name'], 'es comes before fr');
        $this->assertNull($menu['groups'][0]['options'][0]['description']);
        $this->assertEquals([], $menu['groups'][0]['options'][0]['descriptions']);

        // The list carries the editor's languages.
        $list = $this->getJson('/api/admin/menus')->assertOk();
        $this->assertSame(['enabled' => ['pt'], 'default' => 'pt', 'available' => ['en', 'pt', 'es', 'fr']], $list->json('locales'));

        // An admin who reads in French.
        $staff->update(['locale' => 'fr']);
        Sanctum::actingAs($staff->refresh());
        $fr = $this->getJson('/api/admin/menus')->json('data.0');
        $this->assertSame(['Classique', 'Soupe'], [$fr['name'], $fr['groups'][0]['options'][0]['name']]);
        $this->assertSame('O nosso menu.', $fr['description'], 'no French: the tenant default');

        // A save replaces each map: a language left out (or empty) is gone.
        $body = [
            'names' => ['pt' => 'Clássico 2027', 'fr' => ''],
            'groups' => [[
                'id' => $menu['groups'][0]['id'], 'names' => ['en' => 'Starters', 'pt' => 'Entradas'], 'min_choices' => 1, 'max_choices' => 1,
                'options' => [['id' => $menu['groups'][0]['options'][0]['id'], 'names' => ['es' => 'Sopa']]],
            ]],
        ];
        $saved = $this->putJson("/api/admin/menus/{$menu['id']}", $body)->assertOk()->json('data');
        $this->assertEquals(['pt' => 'Clássico 2027'], $saved['names']);
        $this->assertEquals([], $saved['descriptions']);
        $this->assertSame('Entradas', $saved['groups'][0]['name'], 'fr missing: the tenant default, pt');

        // The rules: a name in at least one language, product languages only.
        $this->putJson("/api/admin/menus/{$menu['id']}", ['names' => ['pt' => ' ']] + $body)->assertStatus(422)->assertJsonValidationErrors('names');
        $this->putJson("/api/admin/menus/{$menu['id']}", ['names' => ['de' => 'Klassisch']] + $body)->assertStatus(422)->assertJsonValidationErrors('names');
        $this->putJson("/api/admin/menus/{$menu['id']}", ['names' => ['pt' => str_repeat('x', 121)]] + $body)->assertStatus(422)->assertJsonValidationErrors('names.pt');
        $noName = $body;
        $noName['groups'][0]['options'][0]['names'] = ['en' => ''];
        $this->putJson("/api/admin/menus/{$menu['id']}", $noName)->assertStatus(422)->assertJsonValidationErrors('groups.0.options.0.names');
        $noName['groups'][0]['names'] = [];
        $this->putJson("/api/admin/menus/{$menu['id']}", $noName)->assertStatus(422)->assertJsonValidationErrors('groups.0.names');
    }

    public function test_the_portal_answers_in_the_language_the_client_chose_in_the_app(): void
    {
        [$contact, $deal, $account] = $this->client('Rita Sousa', 'pt');
        $this->menuOn($deal);
        [$space, $layout] = $this->labelledVenue();
        $event = $this->book($space, $deal, '2027-06-12', $layout);
        $this->createMenu([
            'names' => ['en' => 'Classic', 'pt' => 'Clássico', 'es' => 'Clásico'],
            'descriptions' => ['en' => 'Our menu.', 'pt' => 'O nosso menu.'],
            'groups' => [['names' => ['en' => 'Main', 'pt' => 'Prato principal'], 'min_choices' => 1, 'max_choices' => 1, 'options' => [['names' => ['en' => 'Veal', 'pt' => 'Vitela']]]]],
        ]);

        $read = fn (?string $language) => $this->portal('GET', "/events/{$event->id}/menu", $account, language: $language)->assertOk()->json('menus.0');

        // The header first: its first tag, reduced to the language.
        $es = $read('es-ES,pt;q=0.9');
        $this->assertSame(['Clásico', 'Our menu.'], [$es['name'], $es['description']], 'no Spanish description: the tenant default, en');
        $this->assertArrayNotHasKey('names', $es, 'the portal shape is unchanged');
        $this->assertSame('Vitela', $read('pt-PT')['groups'][0]['options'][0]['name']);
        $this->assertSame('Veal', $read('en')['groups'][0]['options'][0]['name']);

        // A language the product does not speak, or no header: the person's
        // own language for this business, here the contact's.
        $this->assertSame('Clássico', $read('de-DE,de;q=0.9')['name']);
        $this->assertSame('Clássico', $read(null)['name']);

        // The API answers in it too, and nothing is saved on the person.
        $stored = User::findOrFail($contact->user_id)->locale;
        $this->portal('GET', '/me', $account, language: 'es')->assertOk()->assertJsonPath('locale', 'es');
        $this->assertSame($stored, User::findOrFail($contact->user_id)->locale);
        $this->assertNotSame('es', $stored);
    }

    public function test_the_kitchen_sheet_is_in_the_staff_members_language(): void
    {
        [, , , $event] = $this->clientEvent();
        $menu = $this->createMenu([
            'names' => ['en' => 'Classic', 'fr' => 'Classique'],
            'groups' => [['names' => ['en' => 'Main', 'fr' => 'Plat'], 'min_choices' => 1, 'max_choices' => 1, 'per_guest' => true, 'options' => [['names' => ['en' => 'Veal', 'fr' => 'Veau']]]]],
        ]);
        $this->guest($event, 'Ana');

        $staff = $this->staff();
        $this->putJson("/api/admin/events/{$event->id}/menu", [
            'base_version' => 0, 'menu_id' => $menu['id'],
            'options' => [$menu['groups'][0]['id'] => [$menu['groups'][0]['options'][0]['id']]],
        ])->assertOk();

        $sheet = $this->getJson("/api/admin/events/{$event->id}/menu/sheet")->assertOk()->json('data');
        $this->assertSame(['Classic', 'Veal'], [$sheet['menus'][0]['name'], $sheet['plates'][0]['name']]);

        $staff->update(['locale' => 'fr']);
        Sanctum::actingAs($staff->refresh());
        $sheet = $this->getJson("/api/admin/events/{$event->id}/menu/sheet")->assertOk()->json('data');
        $this->assertSame(['Classique', 'Veau', 'Veau'], [$sheet['menus'][0]['name'], $sheet['plates'][0]['name'], $sheet['unseated']['plates'][0]['name']]);
    }
}
