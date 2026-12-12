<?php

namespace Tests\Feature\Menus;

use App\Models\Menu;
use App\Models\MenuGroup;
use App\Models\MenuOption;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/**
 * The tenant's menus (root docs/30 §4.1, §4.7): saved whole, groups and
 * options matched by id, retired and never deleted.
 */
class MenuCatalogueTest extends MenusTestCase
{
    public function test_a_menu_is_created_whole_and_read_by_whoever_builds_an_events_menu(): void
    {
        $this->staff();
        $menu = $this->postJson('/api/admin/menus', $this->classic())->assertCreated()->json('data');

        $this->assertSame(['id', 'name', 'names', 'description', 'descriptions', 'photo_url', 'price_per_person', 'for_children', 'is_active', 'position', 'groups'], array_keys($menu));
        $this->assertSame('85.00', $menu['price_per_person']);
        $this->assertSame(['Starters', 'Main course', 'Dessert'], array_column($menu['groups'], 'name'));
        $this->assertSame(['id', 'name', 'names', 'min_choices', 'max_choices', 'per_guest', 'is_active', 'position', 'options'], array_keys($menu['groups'][0]));
        $tofu = collect($menu['groups'][1]['options'])->firstWhere('name', 'Tofu curry');
        $this->assertSame(['vegan'], $tofu['tags']);
        $this->assertSame(['soy'], $tofu['allergens']);
        $this->assertSame('2.50', $tofu['extra_price']);
        $this->assertTrue($menu['groups'][1]['per_guest']);

        // Reading: menu-manage, deal-update or event-manage.
        foreach ([['deal-update'], ['event-manage'], ['menu-manage']] as $i => $permissions) {
            Sanctum::actingAs($this->adminWith($permissions, "reader-{$i}"));
            $this->getJson('/api/admin/menus')->assertOk()->assertJsonPath('data.0.name', 'Classic');
        }

        Sanctum::actingAs($this->adminWith(['deal-read', 'event-read'], 'lookers'));
        $this->getJson('/api/admin/menus')->assertForbidden();

        // Writing: menu-manage only.
        Sanctum::actingAs($this->adminWith(['deal-update', 'event-manage'], 'sellers'));
        $this->postJson('/api/admin/menus', $this->kids())->assertForbidden();
        $this->putJson("/api/admin/menus/{$menu['id']}", $this->classic())->assertForbidden();
        $this->deleteJson("/api/admin/menus/{$menu['id']}")->assertForbidden();
    }

    public function test_saving_again_updates_by_id_creates_without_one_and_retires_what_is_left_out(): void
    {
        $this->staff();
        $menu = $this->postJson('/api/admin/menus', $this->classic())->assertCreated()->json('data');
        [$starters, $mains, $dessert] = $menu['groups'];
        $veal = $mains['options'][0];

        $body = $this->translated([
            'name' => 'Classic 2027', 'price_per_person' => '89.50', 'is_active' => true,
            'groups' => [
                // Starters left out: retired. Mains renamed, Veal kept and
                // renamed, the others left out, a new one added.
                ['id' => $mains['id'], 'name' => 'Mains', 'min_choices' => 1, 'max_choices' => 2, 'per_guest' => true, 'options' => [
                    ['id' => $veal['id'], 'name' => 'Veal medallions', 'tags' => [], 'allergens' => ['milk', 'celery']],
                    ['name' => 'Cod', 'tags' => [], 'allergens' => ['fish']],
                ]],
                ['id' => $dessert['id'], 'name' => 'Dessert', 'min_choices' => 1, 'max_choices' => 1, 'options' => [
                    ['id' => $dessert['options'][0]['id'], 'name' => 'Wedding cake', 'extra_price' => null],
                ]],
                ['name' => 'Coffee', 'min_choices' => 0, 'max_choices' => 1, 'options' => [['name' => 'Espresso']]],
            ],
        ]);

        $saved = $this->putJson("/api/admin/menus/{$menu['id']}", $body)->assertOk()->json('data');

        $this->assertSame('89.50', $saved['price_per_person']);
        $this->assertSame(['Mains', 'Dessert', 'Coffee'], array_column($saved['groups'], 'name'));
        $this->assertSame($mains['id'], $saved['groups'][0]['id']);
        $this->assertSame([$veal['id'], 'Cod'], [$saved['groups'][0]['options'][0]['id'], $saved['groups'][0]['options'][1]['name']]);
        $this->assertSame('Veal medallions', $saved['groups'][0]['options'][0]['name']);
        $this->assertNull($saved['groups'][1]['options'][0]['extra_price']);

        // Retired, never deleted.
        $this->assertFalse(MenuGroup::findOrFail($starters['id'])->is_active);
        $this->assertFalse(MenuOption::findOrFail($mains['options'][1]['id'])->is_active);
        $this->assertSame(3 + 1, MenuGroup::count());
        $this->assertSame(8 + 2, MenuOption::count());

        // The catalogue hides them unless asked.
        $listed = $this->getJson('/api/admin/menus')->json('data.0');
        $this->assertSame(['Mains', 'Dessert', 'Coffee'], array_column($listed['groups'], 'name'));
        $all = $this->getJson('/api/admin/menus?include_retired=1')->json('data.0');
        $this->assertContains('Starters', array_column($all['groups'], 'name'));
        $this->assertFalse(collect($all['groups'])->firstWhere('name', 'Starters')['is_active']);

        // Sending a retired group back with its id brings it back.
        $body['groups'][] = ['id' => $starters['id'], 'names' => ['en' => 'Starters'], 'min_choices' => 1, 'max_choices' => 2, 'options' => []];
        $this->putJson("/api/admin/menus/{$menu['id']}", $body)->assertOk();
        $this->assertTrue(MenuGroup::findOrFail($starters['id'])->is_active);
    }

    public function test_an_id_from_another_menu_never_moves_a_course_or_a_dish(): void
    {
        $this->staff();
        [$classic, $kids] = [$this->postJson('/api/admin/menus', $this->classic())->json('data'), $this->postJson('/api/admin/menus', $this->kids())->json('data')];

        $foreignGroup = $kids['groups'][0]['id'];
        $this->putJson("/api/admin/menus/{$classic['id']}", $this->translated([
            'name' => 'Classic', 'groups' => [['id' => $foreignGroup, 'name' => 'Stolen', 'min_choices' => 0, 'max_choices' => 1, 'options' => []]],
        ]))->assertStatus(422)->assertJsonValidationErrors('groups.0.id');

        $foreignOption = $kids['groups'][0]['options'][0]['id'];
        $this->putJson("/api/admin/menus/{$classic['id']}", $this->translated([
            'name' => 'Classic', 'groups' => [['id' => $classic['groups'][0]['id'], 'name' => 'Starters', 'min_choices' => 0, 'max_choices' => 1, 'options' => [['id' => $foreignOption, 'name' => 'X']]]],
        ]))->assertStatus(422)->assertJsonValidationErrors('groups.0.options.0.id');

        $this->assertSame(['en' => 'Little ones'], Menu::findOrFail($kids['id'])->names);
        $this->assertSame((string) $kids['id'], (string) MenuGroup::findOrFail($foreignGroup)->menu_id);
    }

    public function test_the_rules_of_a_menu(): void
    {
        $this->staff();
        $bad = $this->classic();
        $bad['groups'][0]['max_choices'] = 0;
        $bad['groups'][1]['min_choices'] = 3;
        $bad['groups'][1]['max_choices'] = 2;
        $bad['groups'][2]['options'][0]['allergens'] = ['gluten', 'pollen'];
        $bad['groups'][2]['options'][0]['tags'] = ['keto'];
        $bad['price_per_person'] = '12.345';

        $this->postJson('/api/admin/menus', $bad)->assertStatus(422)->assertJsonValidationErrors([
            'groups.0.max_choices', 'groups.1.max_choices', 'groups.2.options.0.allergens.1', 'groups.2.options.0.tags.0', 'price_per_person',
        ]);
        $this->assertSame(0, Menu::count());
    }

    public function test_retiring_ordering_and_the_photo(): void
    {
        Storage::fake('public');
        $this->staff();
        [$classic, $kids] = [$this->postJson('/api/admin/menus', $this->classic())->json('data'), $this->postJson('/api/admin/menus', $this->kids())->json('data')];
        $third = $this->postJson('/api/admin/menus', $this->translated(['name' => 'Vegan', 'groups' => []]))->assertCreated()->json('data');

        // Order.
        $this->patchJson('/api/admin/menus/order', ['ids' => [$third['id'], $classic['id']]])->assertOk();
        $this->assertSame(['Vegan', 'Classic', 'Little ones'], array_column($this->getJson('/api/admin/menus')->json('data'), 'name'));
        $this->patchJson('/api/admin/menus/order', ['ids' => ['nope']])->assertStatus(422);

        // Retire: gone from the list, kept in the database.
        $this->deleteJson("/api/admin/menus/{$third['id']}")->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertSame(['Classic', 'Little ones'], array_column($this->getJson('/api/admin/menus')->json('data'), 'name'));
        $this->assertCount(3, $this->getJson('/api/admin/menus?include_retired=1')->json('data'));

        // Photo: public disk, under the tenant; replacing deletes the old one.
        $first = $this->post("/api/admin/menus/{$classic['id']}/photo", ['photo' => UploadedFile::fake()->image('menu.jpg', 800, 600)], ['Accept' => 'application/json'])
            ->assertOk()->json('data.photo_url');
        $path = Menu::findOrFail($classic['id'])->photo_path;
        $this->assertMatchesRegularExpression('#^menus/crm/[0-9a-f-]{36}\.jpg$#', $path);
        $this->assertSame('https://crm.crm.test/storage/'.$path, $first);
        Storage::disk('public')->assertExists($path);

        $this->post("/api/admin/menus/{$classic['id']}/photo", ['photo' => UploadedFile::fake()->image('menu.png')], ['Accept' => 'application/json'])->assertOk();
        Storage::disk('public')->assertMissing($path);
        $second = Menu::findOrFail($classic['id'])->photo_path;
        Storage::disk('public')->assertExists($second);

        $this->post("/api/admin/menus/{$classic['id']}/photo", ['photo' => UploadedFile::fake()->create('menu.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertStatus(422);
        $this->post("/api/admin/menus/{$classic['id']}/photo", ['photo' => UploadedFile::fake()->image('huge.jpg')->size(6000)], ['Accept' => 'application/json'])
            ->assertStatus(422);

        $this->deleteJson("/api/admin/menus/{$classic['id']}/photo")->assertOk()->assertJsonPath('data.photo_url', null);
        Storage::disk('public')->assertMissing($second);
    }
}
