<?php

namespace Tests\Feature\Proposals;

use App\Models\Admin;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Proposal;
use App\Models\Resource;
use App\Models\SpaceLayout;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Menus\MenusTestCase;

/**
 * Proposals and contracts (root docs/32): a seller, a prospect who came from
 * the platform, a hall with a layout, and a menu to put on a proposal.
 */
abstract class ProposalsTestCase extends MenusTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    /** Builds and sends proposals for every deal (deal-read-all), and edits events. */
    protected function seller(string $role = 'seller'): Admin
    {
        $admin = $this->adminWith([
            'deal-read', 'deal-read-all', 'deal-update', 'proposal-manage',
            'event-read', 'event-manage', 'contact-read', 'contact-read-all', 'pipeline-manage',
        ], $role);
        Sanctum::actingAs($admin);

        return $admin;
    }

    /**
     * A person linked to the business from the platform who is not a client
     * yet: an account, a deal at the first stage, no user.
     *
     * @return array{0: Contact, 1: Deal, 2: string}
     */
    protected function prospect(string $name = 'Bruno Costa', ?Admin $owner = null, array $contact = []): array
    {
        $account = 'acc_'.Str::random(24);
        $person = $this->contact($name, $owner, ['email' => Str::slug($name).'@example.com', ...$contact]);
        $person->platform_account_id = $account;
        $person->save();
        $deal = $this->deal("Wedding {$name}", $person, $owner);

        // Accepting moves the deal to "Won", and "Won" grants the portal.
        $this->grantingStage();

        return [$person->refresh(), $deal->refresh(), $account];
    }

    /** A hall with a two-table layout. @return array{0: Resource, 1: SpaceLayout} */
    protected function hall(string $name = 'Hall'): array
    {
        $space = $this->space($name.' '.Str::random(4));
        $layout = $this->layoutOf($space, 'Banquet');
        app(\App\Application\UseCases\Plans\SavePlanDocumentUseCase::class)->saveLayout($layout, 0, $this->doc([
            $this->table('t1', 500, 500, seats: 4),
            $this->table('t2', 900, 500, seats: 4),
        ]), null, null);

        return [$space->refresh(), $layout->refresh()];
    }

    /**
     * A draft through the API with a space line, a menu per guest and a
     * discount: 1 500 + 85 × 120 − 500, 23 % tax.
     *
     * @param  array<string, mixed>  $header
     * @param  array<int, array<string, mixed>>|null  $lines
     * @return array<string, mixed> the editor's shape
     */
    protected function draft(Deal $deal, ?Resource $space = null, string $date = '2027-06-12', array $header = [], ?array $lines = null, ?array $menu = null): array
    {
        $id = $this->postJson("/api/admin/deals/{$deal->id}/proposals", array_filter([
            'title' => 'Wedding reception',
            'resource_id' => $space?->id,
            'starts_on' => $space === null ? null : $date,
            'guests_estimate' => 120,
        ], fn ($v) => $v !== null))->assertCreated()->json('data.id');

        return $this->patchJson("/api/admin/proposals/{$id}", [
            'tax_rate' => '23.00',
            ...$header,
            'lines' => $lines ?? array_values(array_filter([
                $space === null ? null : ['kind' => 'space', 'ref' => (string) $space->id, 'description' => 'Hall hire', 'quantity' => 1, 'unit_price' => '1500.00'],
                ['kind' => 'menu', 'ref' => $menu['id'] ?? null, 'description' => 'Classic menu', 'per_guest' => true, 'unit_price' => '85.00'],
                ['kind' => 'discount', 'description' => 'Friends and family', 'unit_price' => '500.00'],
            ])),
        ])->assertOk()->json('data');
    }

    protected function send(string $id): TestResponse
    {
        return $this->postJson("/api/admin/proposals/{$id}/send");
    }

    /** @return array<string, mixed> sent, in the editor's shape */
    protected function sent(Deal $deal, ?Resource $space = null, string $date = '2027-06-12', ?array $menu = null): array
    {
        $draft = $this->draft($deal, $space, $date, menu: $menu);

        return $this->send($draft['id'])->assertOk()->json('data');
    }

    protected function accept(string $account, string $id, ?string $sha = null, array $extra = []): TestResponse
    {
        $sha ??= Proposal::query()->findOrFail($id)->pdf_sha256;

        return $this->portal('POST', "/proposals/{$id}/accept", $account, [
            'signer_name' => 'Bruno Costa',
            'agree' => true,
            'document_sha256' => $sha,
            ...$extra,
        ]);
    }

    /** The number of pages in a PDF mPDF wrote. */
    protected function pages(string $pdf): int
    {
        return preg_match_all('#/Type\s*/Page[^s]#', $pdf);
    }
}
