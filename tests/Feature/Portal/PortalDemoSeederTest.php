<?php

namespace Tests\Feature\Portal;

use App\Models\Activity;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\EventGuest;
use App\Models\EventMenu;
use App\Models\Menu;
use App\Models\PaymentCharge;
use App\Models\PlatformProfile;
use App\Models\Proposal;
use App\Models\ProposalLine;
use App\Models\Resource;
use App\Models\ResourceBooking;
use App\Models\SpaceLayout;
use App\Models\User;
use Database\Seeders\PortalDemoSeeder;
use Illuminate\Support\Facades\Storage;

/**
 * `php artisan portal:seed-demo` (PortalDemoSeeder): the fixed ids the
 * platform's own seed relies on, and that running it again changes nothing.
 * Both parts run here in the one test tenant.
 */
class PortalDemoSeederTest extends PortalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The staff-side steps act as the tenant owner.
        $this->adminWith([], 'owner')->forceFill(['is_tenant_owner' => true])->save();

        // Bruno's proposal stores its PDF.
        Storage::fake('local');
    }

    public function test_the_ids_are_the_ones_the_platform_seed_uses(): void
    {
        // starter_kit_platform/src/cli/seed.ts holds the same five strings.
        $this->assertSame('d0000000-0000-4000-8000-000000000001', PortalDemoSeeder::ANA_ACCOUNT);
        $this->assertSame('d0000000-0000-4000-8000-000000000002', PortalDemoSeeder::BRUNO_ACCOUNT);
        $this->assertSame('d0000000-0000-4000-8000-000000000003', PortalDemoSeeder::CARLA_ACCOUNT);
        $this->assertSame('c0000000-0000-4000-8000-0000000000a1', PortalDemoSeeder::ANA_CONTACT);
        $this->assertSame('c0000000-0000-4000-8000-0000000000b2', PortalDemoSeeder::BRUNO_CONTACT);
        $this->assertSame(['tenant-a' => 'client', 'tenant-b' => 'interested'], PortalDemoSeeder::TENANTS);
    }

    public function test_the_client_is_seeded_once_and_sees_a_complete_event(): void
    {
        $first = app(PortalDemoSeeder::class)->client();
        $second = app(PortalDemoSeeder::class)->client();

        $this->assertSame($first, $second);

        $ana = Contact::findOrFail(PortalDemoSeeder::ANA_CONTACT);
        $this->assertSame(PortalDemoSeeder::ANA_ACCOUNT, $ana->platform_account_id);
        $this->assertSame(['Ana Cliente', 'cliente@demo.test', 'pt'], [$ana->name, $ana->email, $ana->locale]);
        $this->assertTrue($ana->hasPortalAccess());
        $this->assertSame(1, User::query()->where('email', 'cliente@demo.test')->count());

        // Nothing doubled by the second run.
        $this->assertSame(1, Contact::query()->where('platform_account_id', PortalDemoSeeder::ANA_ACCOUNT)->count());
        $this->assertSame(1, Deal::query()->where('contact_id', $ana->id)->count());
        $this->assertSame(1, Resource::query()->where('name', PortalDemoSeeder::SPACE_NAME)->count());
        $this->assertSame(1, SpaceLayout::query()->where('name', PortalDemoSeeder::LAYOUT_NAME)->count());
        $this->assertSame(3, Menu::query()->count());
        $this->assertCount(1, $this->outbox('relationship.became_client'));
        $this->assertCount(2, $this->outbox('profile.published')); // every run publishes

        $deal = Deal::query()->where('contact_id', $ana->id)->sole();
        $this->assertSame(PortalDemoSeeder::DEAL_TITLE, $deal->title);
        $this->assertTrue((bool) $deal->stage->grants_portal);

        $event = ResourceBooking::query()->where('deal_id', $deal->id)->sole();
        $this->assertSame(ResourceBooking::CONFIRMED, $event->state);
        $this->assertTrue($event->starts_at->isFuture());
        $this->assertTrue((bool) $event->resource->customer_can_rearrange);
        $this->assertSame(80, (int) SpaceLayout::query()->where('name', PortalDemoSeeder::LAYOUT_NAME)->value('capacity_seated'));

        $this->assertSame(14, EventGuest::query()->where('event_plan_id', $event->plan->id)->count());
        $this->assertSame(7, (int) $event->plan->fresh()->seated_count);

        $menu = EventMenu::query()->where('booking_id', $event->id)->sole();
        $this->assertSame(EventMenu::DRAFT, $menu->state);
        $this->assertNotNull($menu->menu_id);

        $charges = PaymentCharge::query()->where('booking_id', $event->id)->orderBy('position')->get();
        $this->assertSame(['2700.00', '2100.00', '2100.00', '2100.00'], $charges->map(fn ($c) => (string) $c->amount)->all());
        $this->assertSame([PaymentCharge::PAID, PaymentCharge::PENDING, PaymentCharge::PENDING, PaymentCharge::PENDING], $charges->pluck('state')->all());
        $this->assertSame(PortalDemoSeeder::DEPOSIT_REFERENCE, $charges->first()->reference);

        $profile = PlatformProfile::query()->sole();
        $this->assertSame([true, 'venues', 'Lisboa'], [(bool) $profile->listed, $profile->kind, $profile->city]);

        // What Ana's portal shows: every module, the menu still hers to finish.
        $view = $this->portal('GET', "/events/{$event->id}", PortalDemoSeeder::ANA_ACCOUNT)->assertOk();
        $this->assertSame(['plan', 'guests', 'seating', 'menu', 'payments'], array_column($view->json('modules'), 'type'));
        $this->assertTrue($view->json('can.rearrange'));

        $this->portal('GET', "/events/{$event->id}/menu", PortalDemoSeeder::ANA_ACCOUNT)->assertOk()
            ->assertJsonPath('state', 'draft')
            ->assertJsonPath('locked', false);
    }

    public function test_the_interested_person_is_one_inquiry_however_often_it_runs(): void
    {
        app(PortalDemoSeeder::class)->interested();
        app(PortalDemoSeeder::class)->interested();

        $bruno = Contact::findOrFail(PortalDemoSeeder::BRUNO_CONTACT);
        $this->assertSame(PortalDemoSeeder::BRUNO_ACCOUNT, $bruno->platform_account_id);
        $this->assertSame(['Bruno Interessado', 'interessado@demo.test', 'pt', 'platform'], [$bruno->name, $bruno->email, $bruno->locale, $bruno->source]);
        $this->assertFalse($bruno->hasPortalAccess());

        $deal = Deal::query()->where('contact_id', $bruno->id)->sole();
        $this->assertSame('platform', $deal->source);
        $this->assertSame((string) $this->defaultPipeline()->entryStage()->id, (string) $deal->stage_id);
        $this->assertSame(1, Activity::query()->where('deal_id', $deal->id)->where('via', 'platform')->count());

        $this->assertCount(0, $this->outbox('relationship.became_client'));

        // A proposal waiting for him (root docs/32): sent once, the hall held
        // on a Friday in March, the classic menu per guest, the default terms.
        $proposal = Proposal::query()->where('deal_id', $deal->id)->sole();
        $this->assertSame([Proposal::SENT, 1, 80, 'pt'], [$proposal->effectiveState(), $proposal->version, $proposal->guests_estimate, $proposal->locale]);
        $this->assertSame(3, $proposal->starts_on->month);
        $this->assertTrue($proposal->starts_on->isFriday());
        $this->assertSame(ResourceBooking::HELD, ResourceBooking::findOrFail($proposal->booking_id)->state);
        $menu = $proposal->lines()->where('kind', ProposalLine::MENU)->sole();
        $this->assertTrue($menu->per_guest);
        $this->assertNotNull(Menu::find($menu->ref));
        $this->assertSame(30, $proposal->payment_terms['deposit_percent']);
        $this->assertNotNull($proposal->pdf_sha256);

        // He reads it in the portal as a prospect.
        $this->portal('GET', '/home', PortalDemoSeeder::BRUNO_ACCOUNT)->assertOk()->assertJsonPath('sections.0.type', 'proposals');
        $this->portal('GET', '/proposals/'.$proposal->id, PortalDemoSeeder::BRUNO_ACCOUNT)->assertOk()->assertJsonPath('can.accept', true);

        // An expired one is replaced by a new version on the next run.
        $proposal->update(['valid_until' => Proposal::today()->subDay()->toDateString()]);
        app(PortalDemoSeeder::class)->interested();
        $this->assertSame([Proposal::SENT, 2], [Proposal::query()->where('deal_id', $deal->id)->orderByDesc('version')->first()->effectiveState(), Proposal::query()->where('deal_id', $deal->id)->max('version')]);
    }

    public function test_the_command_refuses_outside_local_and_testing(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('portal:seed-demo')->assertFailed();

        $this->assertNull(Contact::find(PortalDemoSeeder::ANA_CONTACT));
    }
}
