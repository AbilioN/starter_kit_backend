<?php

namespace Tests\Feature\CustomFields;

use App\Application\UseCases\CustomField\ReconcileHostSchemaUseCase;
use App\Models\CustomFieldReconcileRun;
use Tests\TenantTestCase;

/**
 * The ledger has to survive the failure, not only the success.
 *
 * `custom_field_reconcile_runs` exists so that a reconcile which died halfway
 * leaves something an operator can read. The backup system learned this the
 * expensive way in the other direction — 74 runs stuck on `running` because
 * one line sat above the try. This is its mirror image, and it happened here
 * on 2026-09-05: a Horizon worker still holding a registry from before `users`
 * was registered threw while resolving the host, which sat ABOVE the ledger
 * write, so two failed attempts left no trace at all and the definitions sat
 * on `pending` with nothing to explain them.
 */
class ReconcileLedgerTest extends TenantTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsTenant('cfledger');
    }

    public function test_an_unknown_host_still_leaves_a_closed_ledger_row(): void
    {
        $this->assertSame(0, CustomFieldReconcileRun::count());

        try {
            app(ReconcileHostSchemaUseCase::class)->execute('invoices', CustomFieldReconcileRun::TRIGGER_COMMAND);
            $this->fail('An unknown host must still throw.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('invoices', $e->getMessage());
        }

        $run = CustomFieldReconcileRun::sole();

        // Recorded, closed, and naming what was asked for — not "running", and
        // not absent.
        $this->assertSame('invoices', $run->host);
        $this->assertSame(CustomFieldReconcileRun::STATUS_FAILED, $run->status);
        $this->assertNotNull($run->finished_at);
        $this->assertStringContainsString('invoices', (string) $run->error);
    }

    public function test_a_run_that_dies_mid_alter_records_what_had_already_run(): void
    {
        // `intents` said what was MEANT to happen and nothing said what did.
        // MySQL commits implicitly on DDL, so a killed reconcile leaves real
        // columns behind, and `applied` was written only on the success path —
        // the `catch` never touched it. So exactly the run an operator needs
        // to read was the one that recorded nothing.
        //
        // Faked here because the real reconciler is MySQL-only. What the fake
        // reproduces is the shape that matters: one statement lands, the next
        // throws.
        $this->createLiveDefinition();

        // The introspector is MySQL-only too, and it runs first — so faking
        // only the reconciler would throw before `apply()` was ever reached.
        $this->app->bind(\App\Domain\Services\SchemaIntrospectorInterface::class, fn () => new class implements \App\Domain\Services\SchemaIntrospectorInterface
        {
            public function assertUsable(): void {}

            public function snapshot(string $table): \App\Domain\CustomFields\TableSnapshot
            {
                return new \App\Domain\CustomFields\TableSnapshot(
                    columns: ['id' => 'char(36)'],
                    secondaryIndexes: [],
                    declaredRowBytes: 0,
                    rowVersions: 0,
                );
            }

            public function unclaimedFieldColumns(string $table, array $claimedColumns): array
            {
                return [];
            }
        });

        $this->app->bind(\App\Domain\Services\SchemaReconcilerInterface::class, fn () => new class implements \App\Domain\Services\SchemaReconcilerInterface
        {
            public function assertUsable(): void {}

            public function apply(string $table, array $intents, ?callable $onApplied = null): array
            {
                $applied = [['sql' => 'ALTER TABLE `appointments` ADD COLUMN `cf_1` ...', 'intent' => []]];

                if ($onApplied !== null) {
                    $onApplied($applied);
                }

                throw new \RuntimeException('Killed between two ALTERs.');
            }
        });

        try {
            app(ReconcileHostSchemaUseCase::class)->execute('appointments', CustomFieldReconcileRun::TRIGGER_SAVE);
            $this->fail('The reconcile must still throw.');
        } catch (\RuntimeException) {
            // Expected.
        }

        $run = CustomFieldReconcileRun::latest('id')->first();

        $this->assertSame(CustomFieldReconcileRun::STATUS_FAILED, $run->status);
        $this->assertNotNull($run->finished_at);
        // The half that used to be lost: what actually ran before it died.
        $this->assertIsArray($run->applied);
        $this->assertCount(1, $run->applied);
        $this->assertStringContainsString('ADD COLUMN', $run->applied[0]['sql']);
    }

    private function createLiveDefinition(): void
    {
        app(\App\Application\UseCases\CustomField\CreateFieldDefinitionUseCase::class)->execute(
            hostKey: 'appointments',
            fieldType: 'text',
            labels: ['en' => ['label' => 'Contract number']],
        );
    }

    public function test_a_failure_is_never_left_reading_as_work_in_progress(): void
    {
        // The reconciler is MySQL-only, so under the fast gate assertUsable()
        // is what throws — a different failure point from the one above, and
        // the ledger must close for it too.
        try {
            app(ReconcileHostSchemaUseCase::class)->execute('appointments', CustomFieldReconcileRun::TRIGGER_SAVE);
        } catch (\Throwable) {
            // Expected under SQLite.
        }

        foreach (CustomFieldReconcileRun::all() as $run) {
            $this->assertNotSame(
                CustomFieldReconcileRun::STATUS_RUNNING,
                $run->status,
                'A finished attempt must never still read as running.',
            );
        }
    }
}
