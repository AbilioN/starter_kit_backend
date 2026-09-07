<?php

namespace Tests\Feature\CustomFields;

use App\Application\UseCases\CustomField\CreateFieldDefinitionUseCase;
use App\Domain\CustomFields\CustomFieldStates;
use App\Infrastructure\CustomFields\CatalogueLoader;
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
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TenantTestCase;

/**
 * A filterable field finally buys a filter.
 *
 * `is_filterable` is the most consequential thing a tenant decides about a
 * field: it is permanent, it costs one of 48 secondary index slots, and for
 * `text` it narrows the column and spends real row bytes. The configuration
 * screen says all of that out loud — and until now the flag bought **nothing**.
 * No screen filtered, no endpoint took a parameter, and no code outside the
 * schema planner read it.
 *
 * The load-bearing test here is the last one. A filter on a field this reader
 * cannot see must answer exactly what an invented key answers, because a
 * filter that narrows results reads a hidden value without ever returning it.
 */
class CustomFieldFilterTest extends TenantTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsTenant('cffilter');

        Artisan::call('db:seed', ['--class' => RoleSeeder::class, '--force' => true]);
        Artisan::call('db:seed', ['--class' => PermissionSeeder::class, '--force' => true]);
        Artisan::call('db:seed', ['--class' => AgendaSeeder::class, '--force' => true]);

        CatalogueLoader::forget();
    }

    private function defineField(string $type, bool $filterable = true, array $roleRules = []): CustomFieldDefinition
    {
        $definition = app(CreateFieldDefinitionUseCase::class)->execute(
            hostKey: 'appointments',
            fieldType: $type,
            labels: ['en' => ['label' => ucfirst($type).' field'], 'pt' => ['label' => 'Campo '.$type]],
            isFilterable: $filterable,
            roleRules: $roleRules,
            presentation: ['slot' => 'card.badges'],
        );

        $definition->update(['state' => CustomFieldStates::LIVE]);
        CatalogueLoader::forget();

        $this->makeColumnFor($definition);

        return $definition->refresh();
    }

    /**
     * The column the reconciler would have made, made by hand.
     *
     * Built from the type's OWN `columnSpec()` rather than written out, and
     * that is the point: declaring these up front once put an `integer` field
     * in a `VARCHAR` column, and SQLite then compared `'5000' <= '10000'`
     * lexicographically and answered false. A range filter looked broken when
     * the fixture was. The reconciler is MySQL-only, so this is the fast
     * gate's stand-in for it; the real DDL is asserted in
     * SchemaReconcilerMySqlTest.
     */
    private function makeColumnFor(CustomFieldDefinition $definition): void
    {
        $spec = app(\App\Domain\CustomFields\FieldTypeRegistry::class)
            ->require($definition->field_type)
            ->columnSpec((bool) $definition->is_filterable);

        Schema::connection('tenant')->table('appointments', function ($table) use ($spec, $definition) {
            $column = $definition->column_name;

            match ($spec->type) {
                'varchar' => $table->string($column, $spec->length)->nullable(),
                'text' => $table->text($column)->nullable(),
                'mediumtext' => $table->mediumText($column)->nullable(),
                'int' => $table->integer($column)->nullable(),
                'decimal' => $table->decimal($column, $spec->precision, $spec->scale)->nullable(),
                'date' => $table->date($column)->nullable(),
                'tinyint' => $table->boolean($column)->nullable(),
            };
        });
    }

    private function booking(string $title, array $custom, string $day = '2026-09-10'): Appointment
    {
        $appointment = Appointment::create([
            'appointment_type_id' => AppointmentType::where('slug', 'visit')->value('id'),
            'appointment_status_id' => AppointmentStatus::where('slug', 'scheduled')->value('id'),
            'title' => $title,
            'starts_at' => $day.' 10:00:00',
            'ends_at' => $day.' 11:00:00',
        ]);

        $appointment->setTenantFieldValues($custom, array_keys($custom));
        $appointment->save();

        return $appointment->refresh();
    }

    private function actAs(bool $superAdmin = true, array $roleSlugs = []): Admin
    {
        $admin = Admin::factory()->create(['is_super_admin' => $superAdmin, 'is_active' => true]);

        foreach ($roleSlugs as $slug) {
            $role = Role::firstOrCreate(
                ['slug' => $slug],
                ['name' => ucfirst($slug), 'description' => $slug, 'is_active' => true],
            );
            $role->permissions()->syncWithoutDetaching(
                Permission::whereIn('slug', ['appointment-read'])->pluck('id'),
            );
            $admin->roles()->attach($role->id, [
                'assigned_at' => now(), 'assigned_by' => $admin->id, 'is_active' => true,
            ]);
        }

        Sanctum::actingAs($admin->refresh());

        return $admin->refresh();
    }

    /** @param array<string, mixed> $custom */
    private function agenda(array $custom): \Illuminate\Testing\TestResponse
    {
        return $this->getJson('/api/admin/agenda?'.http_build_query([
            'view' => 'week',
            'date' => '2026-09-10',
            'custom' => $custom,
        ]));
    }

    /**
     * The agenda nests groups -> days -> appointments (or weeks, in a month
     * view), so the titles are collected by walking rather than by a path.
     */
    private function titles(\Illuminate\Testing\TestResponse $response): array
    {
        $response->assertOk();

        $titles = [];
        $groups = $response->json('data.groups') ?? [];

        array_walk_recursive($groups, function ($value, $key) use (&$titles) {
            if ($key === 'title') {
                $titles[] = $value;
            }
        });

        sort($titles);

        return array_values(array_unique($titles));
    }

    public function test_a_text_filter_matches_by_prefix_and_uses_the_index(): void
    {
        // `LIKE 'x%'` uses the index the tenant paid for; `LIKE '%x%'` does
        // not. Offering a contains search that quietly scans the table would
        // be worse than offering none.
        $this->defineField('text');
        $this->actAs();

        $this->booking('Signed', ['cf_1' => 'PT-2026-0042']);
        $this->booking('Other', ['cf_1' => 'BR-2026-0099']);

        $this->assertSame(['Signed'], $this->titles($this->agenda(['cf_1' => 'PT-2026'])));
    }

    public function test_a_number_filters_by_range(): void
    {
        // "Bookings worth over 5,000" is what a tenant actually asks; equality
        // on a number is nearly always the wrong tool.
        $this->defineField('integer');
        $this->actAs();

        $this->booking('Small', ['cf_1' => 100]);
        $this->booking('Medium', ['cf_1' => 5000]);
        $this->booking('Large', ['cf_1' => 90000]);

        $this->assertSame(['Large', 'Medium'], $this->titles($this->agenda(['cf_1' => ['from' => 5000]])));
        $this->assertSame(['Medium'], $this->titles($this->agenda(['cf_1' => ['from' => 1000, 'to' => 10000]])));
    }

    public function test_a_date_filters_by_range(): void
    {
        $this->defineField('date');
        $this->actAs();

        $this->booking('Early', ['cf_1' => '2026-01-05']);
        $this->booking('Late', ['cf_1' => '2026-11-30']);

        $this->assertSame(['Late'], $this->titles($this->agenda(['cf_1' => ['from' => '2026-06-01']])));
    }

    public function test_an_empty_filter_does_not_narrow(): void
    {
        // The most common state of a filter bar. An empty box must mean "do
        // not narrow by this", never "match the empty string".
        $this->defineField('text');
        $this->actAs();

        $this->booking('One', ['cf_1' => 'A']);
        $this->booking('Two', ['cf_1' => 'B']);

        $this->assertSame(['One', 'Two'], $this->titles($this->agenda(['cf_1' => ''])));
    }

    public function test_a_value_the_column_cannot_hold_is_refused_rather_than_silently_matching_zero(): void
    {
        // MySQL resolves `cf_2 = 'twelve'` by casting the string to 0, so the
        // filter silently returns every row whose value is zero. A refusal is
        // the honest answer.
        $this->defineField('integer');
        $this->actAs();

        $this->agenda(['cf_1' => 'twelve'])->assertStatus(422);
    }

    public function test_a_field_that_cannot_be_indexed_is_not_offered_as_a_filter(): void
    {
        // `textarea` is MEDIUMTEXT and MySQL answers error 1170 to an index on
        // it, so filtering one would scan the table. The type refuses, whatever
        // the definition row says.
        $this->defineField('textarea', filterable: false);
        $this->actAs();

        $this->agenda(['cf_1' => 'anything'])->assertStatus(422);
    }

    public function test_a_display_only_field_is_not_filterable_either(): void
    {
        // No index was created, so a filter would scan. The tenant chose that
        // when they left the switch off.
        $this->defineField('text', filterable: false);
        $this->actAs();

        $this->agenda(['cf_1' => 'anything'])->assertStatus(422);
    }

    public function test_filtering_a_hidden_field_answers_exactly_what_an_invented_key_answers(): void
    {
        // The load-bearing one. A 403 here would confirm the field exists, and
        // a filter that narrows results reads the value without returning it:
        // `cf_1=Smith` finding a row and `cf_1=Jones` finding none is the
        // whole secret, one guess at a time.
        $role = Role::firstOrCreate(
            ['slug' => 'support'],
            ['name' => 'Support', 'description' => 'support', 'is_active' => true],
        );

        $this->defineField('text', roleRules: ['hidden' => [$role->id]]);
        $this->actAs(superAdmin: false, roleSlugs: ['support']);

        $this->booking('Secret', ['cf_1' => 'PT-2026-0042']);

        $hidden = $this->agenda(['cf_1' => 'PT-2026-0042']);
        $invented = $this->agenda(['cf_99' => 'PT-2026-0042']);

        $hidden->assertStatus(422);
        $invented->assertStatus(422);

        // Same status and the SAME SENTENCE, each naming only the key it was
        // handed back. A different message for the two cases would be the same
        // oracle in slower motion — "no such field" versus "not allowed" tells
        // an attacker which of their guesses was real.
        $this->assertSame(
            trans('validation.custom.unknown_filter', ['field' => 'cf_1']),
            $hidden->json('message'),
        );
        $this->assertSame(
            trans('validation.custom.unknown_filter', ['field' => 'cf_99']),
            $invented->json('message'),
        );
    }

    public function test_the_message_is_in_the_readers_language(): void
    {
        $this->defineField('text');

        $admin = Admin::factory()->create([
            'is_super_admin' => true, 'is_active' => true, 'locale' => 'pt',
        ]);
        Sanctum::actingAs($admin);

        $this->agenda(['cf_99' => 'x'])
            ->assertStatus(422)
            ->assertJsonFragment(['Esta empresa não tem um campo filtrável chamado cf_99.']);
    }
}
