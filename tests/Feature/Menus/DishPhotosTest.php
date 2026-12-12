<?php

namespace Tests\Feature\Menus;

use App\Models\MenuOption;
use App\Models\MenuOptionPhoto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/**
 * Photos per dish (root docs/31 §3): up to six, ordered, on the public
 * disk; deleting one deletes its file, retiring the dish keeps them.
 */
class DishPhotosTest extends MenusTestCase
{
    private function upload(string $optionId, string $name = 'dish.jpg'): TestResponse
    {
        return $this->post("/api/admin/menu-options/{$optionId}/photos", ['photo' => UploadedFile::fake()->image($name, 400, 300)], ['Accept' => 'application/json']);
    }

    public function test_a_dish_takes_up_to_six_photos_in_order_and_deleting_one_deletes_its_file(): void
    {
        Storage::fake('public');
        $classic = $this->createMenu($this->classic());
        $veal = $this->optionId($classic, 'Main course', 'Veal');
        $this->staff();

        $ids = [];

        foreach (range(0, 5) as $i) {
            $photo = $this->upload($veal, "veal-{$i}.jpg")->assertCreated()->json('data');
            $this->assertSame(['id', 'url', 'position'], array_keys($photo));
            $this->assertSame($i, $photo['position']);
            $this->assertMatchesRegularExpression('#^https://crm\.crm\.test/storage/menus/crm/[0-9a-f-]{36}\.jpg$#', $photo['url']);
            $ids[] = $photo['id'];
        }

        // A seventh is refused, and leaves no file behind.
        $this->upload($veal, 'seventh.jpg')->assertStatus(422)->assertJsonValidationErrors('photo');
        $this->assertSame(6, MenuOptionPhoto::query()->where('option_id', $veal)->count());
        $this->assertCount(6, Storage::disk('public')->files('menus/crm'));

        // jpg, png or webp, 5 MB at most.
        $other = $this->optionId($classic, 'Main course', 'Sea bass');
        $this->post("/api/admin/menu-options/{$other}/photos", ['photo' => UploadedFile::fake()->create('menu.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('photo');
        $this->post("/api/admin/menu-options/{$other}/photos", ['photo' => UploadedFile::fake()->image('huge.jpg')->size(6000)], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('photo');
        $this->upload($other)->assertCreated();

        // Order: those named first, the rest as they were.
        $ordered = $this->patchJson("/api/admin/menu-options/{$veal}/photos/order", ['ids' => [$ids[5], $ids[2]]])->assertOk()->json('data');
        $this->assertSame([$ids[5], $ids[2], $ids[0], $ids[1], $ids[3], $ids[4]], array_column($ordered, 'id'));
        $this->assertSame([0, 1, 2, 3, 4, 5], array_column($ordered, 'position'));
        $foreign = MenuOptionPhoto::query()->where('option_id', $other)->value('id');
        $this->patchJson("/api/admin/menu-options/{$veal}/photos/order", ['ids' => [$foreign]])->assertStatus(422)->assertJsonValidationErrors('ids');

        // Delete: the file goes, the others close the gap.
        $path = MenuOptionPhoto::findOrFail($ids[2])->path;
        Storage::disk('public')->assertExists($path);
        $left = $this->deleteJson("/api/admin/menu-option-photos/{$ids[2]}")->assertOk()->json('data');
        Storage::disk('public')->assertMissing($path);
        $this->assertSame([$ids[5], $ids[0], $ids[1], $ids[3], $ids[4]], array_column($left, 'id'));
        $this->assertSame([0, 1, 2, 3, 4], array_column($left, 'position'));
        $this->upload($veal)->assertCreated()->assertJsonPath('data.position', 5);

        // menu-manage only.
        Sanctum::actingAs($this->adminWith(['deal-update', 'event-manage'], 'sellers'));
        $this->upload($veal)->assertForbidden();
        $this->deleteJson("/api/admin/menu-option-photos/{$ids[0]}")->assertForbidden();
        $this->patchJson("/api/admin/menu-options/{$veal}/photos/order", ['ids' => [$ids[0]]])->assertForbidden();
    }

    public function test_photos_show_in_the_catalogue_and_both_views_and_a_retired_dish_keeps_them(): void
    {
        Storage::fake('public');
        $classic = $this->createMenu($this->classic());
        [, , $account, $event] = $this->clientEvent();
        $veal = $this->optionId($classic, 'Main course', 'Veal');
        $this->staff();
        $first = $this->upload($veal, 'a.jpg')->json('data');
        $second = $this->upload($veal, 'b.png')->json('data');
        $photos = [['id' => $first['id'], 'url' => $first['url']], ['id' => $second['id'], 'url' => $second['url']]];

        $option = fn (array $menu) => collect(collect($menu['groups'])->firstWhere('name', 'Main course')['options'])->firstWhere('id', $veal);

        $this->assertSame($photos, $option($this->getJson('/api/admin/menus')->json('data.0'))['photos']);
        $this->assertSame([], collect($this->getJson('/api/admin/menus')->json('data.0.groups.0.options'))->pluck('photos')->flatten()->all(), 'a dish without photos has none');

        // Picked for the event: both views carry them.
        $this->putJson("/api/admin/events/{$event->id}/menu", ['base_version' => 0] + $this->fullSelection($classic))->assertOk();
        $this->assertSame($photos, $option($this->getJson("/api/admin/events/{$event->id}/menu")->json('data.menus.0'))['photos']);
        $this->assertSame($photos, $option($this->portal('GET', "/events/{$event->id}/menu", $account)->json('menus.0'))['photos']);

        // Retired (left out of the menu): it keeps its photos, and the
        // event that picked it still shows them.
        $body = ['names' => $classic['names'], 'price_per_person' => $classic['price_per_person'], 'groups' => array_map(fn (array $g) => [
            'id' => $g['id'], 'names' => $g['names'], 'min_choices' => $g['min_choices'], 'max_choices' => $g['max_choices'], 'per_guest' => $g['per_guest'],
            'options' => array_values(array_map(
                fn (array $o) => ['id' => $o['id'], 'names' => $o['names'], 'tags' => $o['tags'], 'allergens' => $o['allergens'], 'extra_price' => $o['extra_price']],
                array_filter($g['options'], fn (array $o) => $o['id'] !== $veal),
            )),
        ], $classic['groups'])];
        $this->putJson("/api/admin/menus/{$classic['id']}", $body)->assertOk();
        $this->assertFalse(MenuOption::findOrFail($veal)->is_active);
        $this->assertSame(2, MenuOptionPhoto::query()->where('option_id', $veal)->count());
        Storage::disk('public')->assertExists(MenuOptionPhoto::query()->where('option_id', $veal)->pluck('path')->all());
        $this->assertSame($photos, $option($this->portal('GET', "/events/{$event->id}/menu", $account)->json('menus.0'))['photos']);
        $this->assertSame($photos, $option($this->getJson('/api/admin/menus?include_retired=1')->json('data.0'))['photos']);
    }
}
