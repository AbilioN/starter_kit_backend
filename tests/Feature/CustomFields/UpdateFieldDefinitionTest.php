<?php

namespace Tests\Feature\CustomFields;

use App\Application\UseCases\CustomField\CreateFieldDefinitionUseCase;
use App\Application\UseCases\CustomField\UpdateFieldDefinitionUseCase;
use App\Domain\CustomFields\CustomFieldStates;
use App\Domain\Exceptions\CustomFieldConflictException;
use App\Infrastructure\CustomFields\CatalogueLoader;
use App\Jobs\ReconcileTenantFieldSchema;
use App\Models\CustomFieldDefinition;
use App\Models\CustomFieldLabel;
use App\Models\CustomFieldRoleRule;
use App\Models\Role;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Tests\TenantTestCase;

/**
 * Correcting and retiring a field.
 *
 * The API was create-and-reconcile only, so a typo in a label was permanent —
 * and a configuration surface where nothing can be undone is not a
 * configuration surface.
 *
 * The DDL half is MySQL-only and lives in the `mysql-ddl` group; what these
 * assert is the decision layer: what may be edited, what may not, and what
 * retiring does to a definition.
 */
class UpdateFieldDefinitionTest extends TenantTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsTenant('fieldedit');

        Artisan::call('db:seed', ['--class' => RoleSeeder::class, '--force' => true]);
        Artisan::call('db:seed', ['--class' => PermissionSeeder::class, '--force' => true]);

        CatalogueLoader::forget();
    }

    private function makeField(array $labels = ['pt' => ['label' => 'Original']], array $rules = [])
    {
        $definition = app(CreateFieldDefinitionUseCase::class)->execute(
            hostKey: 'appointments',
            fieldType: 'text',
            labels: $labels,
            isFilterable: false,
            roleRules: $rules,
            presentation: [],
        );

        $definition->update(['state' => CustomFieldStates::LIVE]);
        CatalogueLoader::forget();

        return $definition->refresh();
    }

    public function test_a_label_typo_can_be_corrected(): void
    {
        $field = $this->makeField(['pt' => ['label' => 'Nmero do contrato']]);

        app(UpdateFieldDefinitionUseCase::class)->execute($field, [
            'pt' => ['label' => 'Número do contrato'],
        ]);

        $this->assertSame(
            'Número do contrato',
            CustomFieldLabel::where('definition_id', $field->id)->where('locale', 'pt')->value('label'),
        );
    }

    public function test_editing_one_language_never_deletes_another(): void
    {
        // The editor sends only the languages the tenant currently offers, so
        // replacing the set would delete a translation authored before a
        // locale was switched off — the exact thing the Languages screen
        // promises never happens.
        $field = $this->makeField([
            'pt' => ['label' => 'Contrato'],
            'fr' => ['label' => 'Contrat'],
        ]);

        app(UpdateFieldDefinitionUseCase::class)->execute($field, [
            'pt' => ['label' => 'Contrato assinado'],
        ]);

        $this->assertSame(
            'Contrat',
            CustomFieldLabel::where('definition_id', $field->id)->where('locale', 'fr')->value('label'),
        );
    }

    public function test_unticking_a_role_rule_removes_it(): void
    {
        // Rules ARE replaced, unlike labels: a role absent from the payload
        // means the tenant unticked it, and merging would make a rule
        // impossible to remove.
        $roleId = Role::where('slug', 'support')->value('id') ?? Role::first()->id;

        $field = $this->makeField(rules: ['hidden' => [$roleId]]);

        $this->assertSame(1, CustomFieldRoleRule::where('definition_id', $field->id)->count());

        app(UpdateFieldDefinitionUseCase::class)->execute($field, ['pt' => ['label' => 'Original']], []);

        $this->assertSame(0, CustomFieldRoleRule::where('definition_id', $field->id)->count());
    }

    public function test_clearing_a_name_removes_that_translation(): void
    {
        // The editor draws a tab per language, so an empty one is somebody
        // deleting a translation. Merging it away instead would bring the old
        // text straight back on the next read — a save that looks like it
        // silently did nothing.
        $field = $this->makeField([
            'pt' => ['label' => 'Contrato'],
            'fr' => ['label' => 'Contrat'],
        ]);

        app(UpdateFieldDefinitionUseCase::class)->execute($field, [
            'pt' => ['label' => 'Contrato'],
            'fr' => ['label' => ''],
        ]);

        $this->assertNull(
            CustomFieldLabel::where('definition_id', $field->id)->where('locale', 'fr')->value('label'),
        );
        $this->assertSame(
            'Contrato',
            CustomFieldLabel::where('definition_id', $field->id)->where('locale', 'pt')->value('label'),
        );
    }

    public function test_clearing_every_name_is_refused(): void
    {
        // A field with no name in any language has nothing for the catalogue
        // to fall back to, so the last one cannot be cleared.
        $field = $this->makeField(['pt' => ['label' => 'Contrato']]);

        $this->expectException(CustomFieldConflictException::class);

        app(UpdateFieldDefinitionUseCase::class)->execute($field, ['pt' => ['label' => '  ']]);
    }

    public function test_the_endpoint_accepts_a_cleared_name(): void
    {
        // The create request refuses an empty label; this one must not, or
        // clearing a translation is impossible from the screen that offers it.
        $field = $this->makeField([
            'pt' => ['label' => 'Contrato'],
            'fr' => ['label' => 'Contrat'],
        ]);

        $admin = \App\Models\Admin::factory()->create(['is_super_admin' => true, 'is_active' => true]);
        \Laravel\Sanctum\Sanctum::actingAs($admin);

        $this->patchJson("/api/admin/custom-fields/{$field->id}", [
            'labels' => [
                'pt' => ['label' => 'Contrato'],
                'fr' => ['label' => ''],
            ],
        ])->assertOk()->assertJsonMissingPath('data.labels.fr');
    }

    public function test_a_field_cannot_be_left_nameless(): void
    {
        $this->expectException(CustomFieldConflictException::class);

        app(UpdateFieldDefinitionUseCase::class)->execute($this->makeField(), []);
    }

    public function test_retiring_moves_it_out_of_the_live_set(): void
    {
        $field = $this->makeField();

        $retired = app(UpdateFieldDefinitionUseCase::class)->retire($field);

        $this->assertSame(CustomFieldStates::RETIRING, $retired->state);
    }

    public function test_a_field_still_being_created_cannot_be_retired(): void
    {
        // Its column was never made, so there is nothing to rename and nothing
        // to keep — retiring it would leave a row the planner revisits forever
        // looking for a column that does not exist.
        $field = $this->makeField();
        $field->update(['state' => CustomFieldStates::PENDING]);

        $this->expectException(CustomFieldConflictException::class);

        app(UpdateFieldDefinitionUseCase::class)->retire($field->refresh());
    }

    public function test_a_failed_field_can_be_retired_and_stops_costing_quota(): void
    {
        // It counted against `limits.max_custom_fields` while `failed`, and
        // nothing anywhere could release it — a field that lost its reconcile
        // to an exhausted index budget was a permanent charge against a paid
        // quota. A tenant on ten fields lost a tenth of what they pay for to
        // one mistake.
        $field = $this->makeField();
        $field->update(['state' => CustomFieldStates::FAILED]);

        $this->assertSame(1, CustomFieldDefinition::query()->countsTowardPlanLimit()->count());

        $retired = app(UpdateFieldDefinitionUseCase::class)->retire($field->refresh());

        $this->assertSame(CustomFieldStates::RETIRING, $retired->state);
        $this->assertSame(0, CustomFieldDefinition::query()->countsTowardPlanLimit()->count());
    }

    public function test_a_retiring_field_can_no_longer_be_edited(): void
    {
        $field = $this->makeField();
        app(UpdateFieldDefinitionUseCase::class)->retire($field);

        $this->expectException(CustomFieldConflictException::class);

        app(UpdateFieldDefinitionUseCase::class)->execute(
            $field->refresh(),
            ['pt' => ['label' => 'Too late']],
        );
    }

    public function test_the_retire_endpoint_actually_answers(): void
    {
        // Written because it did not. Every other test in this file calls the
        // use case directly, and the one that hit DELETE asserted a 403 and so
        // stopped before the dispatch — which passed three arguments to a job
        // taking four required ones and threw on every single request. A
        // button that cannot succeed under any input needs a test that presses
        // it, not one that proves it is guarded.
        Bus::fake();

        $field = $this->makeField();

        $admin = \App\Models\Admin::factory()->create(['is_super_admin' => true, 'is_active' => true]);
        \Laravel\Sanctum\Sanctum::actingAs($admin);

        $this->deleteJson("/api/admin/custom-fields/{$field->id}")
            ->assertStatus(202)
            ->assertJsonPath('data.state', CustomFieldStates::RETIRING);

        // The rename is the queued half. Asserting the dispatch is the only
        // thing the fast gate can say about it: `afterCommit` inside
        // RefreshDatabase's never-committed transaction would otherwise
        // discard the job entirely.
        Bus::assertDispatched(ReconcileTenantFieldSchema::class);
    }

    public function test_the_endpoint_refuses_a_change_of_type(): void
    {
        // Changing the type or filterability is a REBUILD with its own
        // reconciler mode and its own pre-check. Accepting it behind a label
        // edit would smuggle the riskiest DDL in the feature in as a footnote.
        $field = $this->makeField();

        $admin = \App\Models\Admin::factory()->create(['is_super_admin' => true, 'is_active' => true]);
        \Laravel\Sanctum\Sanctum::actingAs($admin);

        $this->patchJson("/api/admin/custom-fields/{$field->id}", [
            'labels' => ['pt' => ['label' => 'Original']],
            'field_type' => 'integer',
            'is_filterable' => true,
        ])->assertOk();

        // Accepted the label, ignored the rest.
        $this->assertSame('text', $field->fresh()->field_type);
        $this->assertFalse((bool) $field->fresh()->is_filterable);
    }
}
