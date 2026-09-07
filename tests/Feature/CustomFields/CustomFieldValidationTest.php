<?php

namespace Tests\Feature\CustomFields;

use App\Application\UseCases\CustomField\CreateFieldDefinitionUseCase;
use App\Domain\CustomFields\CustomFieldStates;
use App\Infrastructure\CustomFields\CatalogueLoader;
use App\Jobs\ReconcileTenantFieldSchema;
use App\Models\Admin;
use App\Models\Appointment;
use App\Models\AppointmentStatus;
use App\Models\AppointmentType;
use App\Models\CustomFieldDefinition;
use App\Models\Permission;
use App\Models\Role;
use Database\Seeders\AgendaSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TenantTestCase;

/**
 * A value the column will not take must be refused at the door.
 *
 * Until now nothing checked a custom value anywhere. That was survivable while
 * `text` was the only type; it stopped being survivable the moment `integer`,
 * `decimal`, `date`, `checkbox` and `select` shipped, because under
 * `STRICT_TRANS_TABLES` every one of them rejects ordinary mistyping at the
 * DATABASE — a 500 with a raw driver message, and on the create path a real
 * appointment already written, so the retry produces a duplicate.
 *
 * These tests are the fast gate's half of that: the rules, the tenant's own
 * label in the message, and — the one that matters most — that a refusal
 * leaves nothing behind.
 *
 * **What this gate cannot show you.** It runs on SQLite, which accepts an
 * over-long VARCHAR and a non-numeric INT without complaint. So these tests
 * do not reproduce the 500 — on this engine the unvalidated write returns 201
 * and stores nonsense. They assert the REFUSAL, which is the thing that has to
 * be true on both engines; the production symptom is MySQL's, and
 * `--group=mysql-ddl` is where the column types themselves are asserted.
 */
class CustomFieldValidationTest extends TenantTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsTenant('cfvalid');

        Artisan::call('db:seed', ['--class' => RoleSeeder::class, '--force' => true]);
        Artisan::call('db:seed', ['--class' => PermissionSeeder::class, '--force' => true]);
        Artisan::call('db:seed', ['--class' => AgendaSeeder::class, '--force' => true]);

        // The reconciler is MySQL-only, so the columns are made by hand here.
        // What this suite asserts is the refusal, not the DDL.
        Schema::connection('tenant')->table('appointments', function ($table) {
            $table->string('cf_1', 190)->nullable();
            $table->integer('cf_2')->nullable();
            $table->decimal('cf_3', 14, 4)->nullable();
            $table->date('cf_4')->nullable();
            $table->string('cf_5', 64)->nullable();
        });

        CatalogueLoader::forget();
    }

    /** @param array<string, mixed> $presentation */
    private function defineField(string $type, bool $filterable = true, array $presentation = [], array $roleRules = []): CustomFieldDefinition
    {
        $definition = app(CreateFieldDefinitionUseCase::class)->execute(
            hostKey: 'appointments',
            fieldType: $type,
            labels: [
                'en' => ['label' => 'Contract number'],
                'pt' => ['label' => 'Nº de contrato'],
            ],
            isFilterable: $filterable,
            roleRules: $roleRules,
            presentation: $presentation,
        );

        $definition->update(['state' => CustomFieldStates::LIVE]);
        CatalogueLoader::forget();

        return $definition->refresh();
    }

    private function actAsWriter(bool $superAdmin = true): Admin
    {
        $admin = Admin::factory()->create(['is_super_admin' => $superAdmin, 'is_active' => true]);

        if (! $superAdmin) {
            $role = Role::firstOrCreate(
                ['slug' => 'dispatcher'],
                ['name' => 'Dispatcher', 'description' => 'writes', 'is_active' => true],
            );
            $role->permissions()->syncWithoutDetaching(Permission::whereIn('slug', [
                'appointment-read', 'appointment-create', 'appointment-update',
            ])->pluck('id'));
            $admin->roles()->attach($role->id, [
                'assigned_at' => now(), 'assigned_by' => $admin->id, 'is_active' => true,
            ]);
        }

        Sanctum::actingAs($admin->refresh());

        return $admin->refresh();
    }

    /** @param array<string, mixed> $custom */
    private function payload(array $custom): array
    {
        return [
            'title' => 'A booking',
            'starts_at' => '2026-09-10 10:00:00',
            'ends_at' => '2026-09-10 11:00:00',
            'appointment_type_id' => AppointmentType::where('slug', 'visit')->value('id'),
            'appointment_status_id' => AppointmentStatus::where('slug', 'scheduled')->value('id'),
            'custom' => $custom,
        ];
    }

    public function test_a_value_too_long_for_the_column_is_422_not_500(): void
    {
        $this->defineField('text');
        $this->actAsWriter();

        $this->postJson('/api/admin/appointments', $this->payload(['cf_1' => str_repeat('x', 191)]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('cf_1');
    }

    public function test_a_refused_value_leaves_no_appointment_behind(): void
    {
        // The one that matters most. Custom values are written AFTER the row
        // exists — they have to be, the model needs an id — so validating
        // afterwards left a real appointment behind on every mistype, and the
        // tenant's retry produced a duplicate.
        $this->defineField('integer');
        $this->actAsWriter();

        $before = Appointment::count();

        $this->postJson('/api/admin/appointments', $this->payload(['cf_1' => 'not a number']))
            ->assertStatus(422);

        $this->assertSame($before, Appointment::count());
    }

    public function test_each_type_refuses_what_its_column_refuses(): void
    {
        $this->defineField('text');                     // cf_1 varchar(190)
        $this->defineField('integer');                  // cf_2 int
        $this->defineField('decimal');                  // cf_3 decimal(14,4)
        $this->defineField('date');                     // cf_4 date
        $this->actAsWriter();

        $cases = [
            'cf_2' => 'twelve',
            // A fifth decimal is not a rounding opportunity — MySQL would
            // round it away in silence, which is the one thing a money column
            // must not do.
            'cf_3' => '10.00005',
            // `date` would accept "next tuesday"; the column would not.
            'cf_4' => 'next tuesday',
        ];

        foreach ($cases as $column => $bad) {
            $this->postJson('/api/admin/appointments', $this->payload([$column => $bad]))
                ->assertStatus(422)
                ->assertJsonValidationErrors($column);
        }
    }

    public function test_a_select_refuses_a_key_the_tenant_never_offered(): void
    {
        // The stored value is an option KEY, and the option list is the
        // tenant's. A key outside it is a value nothing can ever render.
        $this->defineField('select', presentation: ['items' => [
            'options' => [['key' => 'hall_a', 'labels' => ['en' => 'Main hall']]],
        ]]);
        $this->actAsWriter();

        $this->postJson('/api/admin/appointments', $this->payload(['cf_1' => 'hall_z']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('cf_1');

        $this->postJson('/api/admin/appointments', $this->payload(['cf_1' => 'hall_a']))
            ->assertStatus(201);
    }

    public function test_the_message_names_the_tenants_own_field_in_the_readers_language(): void
    {
        // Without setAttributeNames() the message reads "The cf 1 field must be
        // an integer" — naming a storage detail the tenant has never seen.
        $this->defineField('integer');
        $admin = Admin::factory()->create([
            'is_super_admin' => true, 'is_active' => true, 'locale' => 'pt',
        ]);
        Sanctum::actingAs($admin);

        $response = $this->postJson('/api/admin/appointments', $this->payload(['cf_1' => 'doze']))
            ->assertStatus(422);

        $message = $response->json('errors.cf_1.0');

        $this->assertStringContainsString('Nº de contrato', $message);
        $this->assertStringNotContainsString('cf_1', $message);
    }

    public function test_a_required_field_cannot_be_left_empty_on_create(): void
    {
        $this->defineField('text', presentation: ['is_required' => true]);
        $this->actAsWriter();

        $this->postJson('/api/admin/appointments', $this->payload([]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('cf_1');
    }

    public function test_required_applies_to_the_owner_too(): void
    {
        // `is_required` is not a permission denial — it is the tenant saying
        // the record is incomplete without it. The person who set the rule is
        // `is_super_admin`, so exempting bypass would exempt them from their
        // own rule.
        $this->defineField('text', presentation: ['is_required' => true]);
        $this->actAsWriter(superAdmin: true);

        $this->postJson('/api/admin/appointments', $this->payload(['cf_1' => '']))
            ->assertStatus(422);
    }

    public function test_an_edit_that_does_not_touch_a_required_field_still_saves(): void
    {
        // A rule added after this form was loaded must not make an unrelated
        // edit unsubmittable. On a PATCH, a field absent from the payload is
        // untouched rather than cleared.
        $definition = $this->defineField('text', presentation: ['is_required' => true]);
        $this->actAsWriter();

        $appointment = Appointment::create([
            'appointment_type_id' => AppointmentType::where('slug', 'visit')->value('id'),
            'appointment_status_id' => AppointmentStatus::where('slug', 'scheduled')->value('id'),
            'title' => 'Existing',
            'starts_at' => '2026-09-10 10:00:00',
            'ends_at' => '2026-09-10 11:00:00',
        ]);

        $this->patchJson("/api/admin/appointments/{$appointment->id}", ['title' => 'Renamed'])
            ->assertOk();

        $this->assertSame('Renamed', $appointment->fresh()->title);
        $this->assertSame(CustomFieldStates::LIVE, $definition->fresh()->state);
    }

    public function test_a_select_option_list_can_be_authored_and_amended(): void
    {
        // The reconciler is MySQL-only and the queue is `sync` here, so the
        // job would run inline and refuse. What it DOES is asserted against
        // the real engine in SchemaReconcilerMySqlTest; what matters here is
        // that the option list survives the round trip.
        Bus::fake([ReconcileTenantFieldSchema::class]);

        // The `select` type shipped unusable: it could be created, it took a
        // real column and an index slot, and its dropdown was permanently
        // empty because `items` was validated on the way in and then dropped
        // by the controller's presentation whitelist. Nothing in the product
        // could put a choice in it.
        $admin = Admin::factory()->create(['is_super_admin' => true, 'is_active' => true]);
        Sanctum::actingAs($admin);

        $created = $this->postJson('/api/admin/custom-fields', [
            'host' => 'appointments',
            'field_type' => 'select',
            'labels' => ['en' => ['label' => 'Room']],
            'items' => ['options' => [
                ['key' => 'hall_a', 'labels' => ['en' => 'Main hall', 'pt' => 'Salão Nobre']],
            ]],
        ])->assertStatus(202);

        $id = $created->json('data.id');
        $this->assertSame('hall_a', $created->json('data.items.options.0.key'));

        // Amendable afterwards: adding a room is ordinary business change,
        // not a rebuild.
        $this->patchJson("/api/admin/custom-fields/{$id}", [
            'labels' => ['en' => ['label' => 'Room']],
            'items' => ['options' => [
                ['key' => 'hall_a', 'labels' => ['en' => 'Main hall']],
                ['key' => 'hall_b', 'labels' => ['en' => 'Side hall']],
            ]],
        ])->assertOk()->assertJsonCount(2, 'data.items.options');
    }

    public function test_an_option_key_that_would_break_the_value_validator_is_refused(): void
    {
        Bus::fake([ReconcileTenantFieldSchema::class]);

        // The value validator builds `in:a,b,c` from these keys, so a key
        // carrying a comma would silently widen the allow-list.
        $admin = Admin::factory()->create(['is_super_admin' => true, 'is_active' => true]);
        Sanctum::actingAs($admin);

        $this->postJson('/api/admin/custom-fields', [
            'host' => 'appointments',
            'field_type' => 'select',
            'labels' => ['en' => ['label' => 'Room']],
            'items' => ['options' => [['key' => 'hall_a,hall_b']]],
        ])->assertStatus(422)->assertJsonValidationErrors('items.options.0.key');
    }

    public function test_a_field_this_writer_may_not_write_is_dropped_rather_than_refused(): void
    {
        // A readonly field arriving in a payload is reported in
        // `ignored_fields`, never 422 — a stale form must stay submittable.
        // The validator must therefore not see it either, or the drop becomes
        // a refusal by another route.
        $role = Role::firstOrCreate(
            ['slug' => 'dispatcher'],
            ['name' => 'Dispatcher', 'description' => 'writes', 'is_active' => true],
        );

        $this->defineField('integer', roleRules: ['readonly' => [$role->id]]);
        $this->actAsWriter(superAdmin: false);

        $this->postJson('/api/admin/appointments', $this->payload(['cf_1' => 'not a number']))
            ->assertStatus(201)
            ->assertJsonPath('ignored_fields', ['cf_1']);
    }
}
