<?php

namespace App\Http\Controllers\Api\Admin\Proposals;

use App\Application\CustomFields\FieldViewerFactory;
use App\Application\Proposals\PaymentTerms;
use App\Application\Proposals\ProposalAccess;
use App\Application\Proposals\ProposalDocument;
use App\Application\Proposals\ProposalPresenter;
use App\Application\UseCases\CustomField\ProjectCustomFieldsUseCase;
use App\Application\UseCases\Proposals\AcceptProposalUseCase;
use App\Application\UseCases\Proposals\ManageProposalsUseCase;
use App\Application\UseCases\Proposals\SendProposalUseCase;
use App\Domain\Exceptions\AuthorizationException;
use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Deal;
use App\Models\Proposal;
use App\Models\ProposalAcceptance;
use App\Models\ProposalLine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Proposals as staff build them (root docs/32 §5.3).
 *
 * Reading needs `deal-read` on a readable deal; changing needs
 * `proposal-manage` AND edit rights on the deal (ProposalAccess). A
 * proposal answers in the editor's shape, with `can` saying what this
 * person may do with it now.
 */
class ProposalController extends Controller
{
    private const MONEY = ['numeric', 'min:0', 'max:9999999.99', 'decimal:0,2'];

    private const MAX_LINES = 200;

    public function __construct(
        private ProposalAccess $access,
        private ProposalPresenter $presenter,
        private ProposalDocument $document,
        private ManageProposalsUseCase $manage,
        private ProjectCustomFieldsUseCase $fields,
        private FieldViewerFactory $viewers,
    ) {}

    /** Every proposal the reader can read, newest first, paginated. */
    public function index(Request $request): JsonResponse
    {
        $admin = $this->admin($request);

        if (! $this->access->mayList($admin)) {
            throw new AuthorizationException(__('proposals.errors.not_readable'));
        }

        $data = $request->validate([
            'state' => ['sometimes', 'nullable', Rule::in([Proposal::DRAFT, Proposal::SENT, Proposal::ACCEPTED, Proposal::DECLINED, Proposal::WITHDRAWN, Proposal::EXPIRED])],
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $viewer = $this->viewers->forAdmin($admin);
        $today = Proposal::today()->toDateString();

        $query = Proposal::query()
            ->with('deal.contact')
            // The deal's row rule, inside the query: a proposal of a deal
            // this person cannot read is not there, and never matches a search.
            ->whereHas('deal', fn ($q) => $this->fields->scopeReadable('deals', $q, $viewer))
            ->when($data['state'] ?? null, function ($q, string $state) use ($today) {
                match ($state) {
                    Proposal::EXPIRED => $q->where('state', Proposal::SENT)->where('valid_until', '<', $today),
                    Proposal::SENT => $q->where('state', Proposal::SENT)->where('valid_until', '>=', $today),
                    default => $q->where('state', $state),
                };
            })
            ->when(trim((string) ($data['q'] ?? '')) !== '', function ($q) use ($data) {
                $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $data['q'])).'%';
                $q->where(fn ($w) => $w->where('number', 'like', $term)
                    ->orWhere('title', 'like', $term)
                    ->orWhereHas('deal.contact', fn ($c) => $c->where('name', 'like', $term)));
            })
            ->orderByDesc('created_at')
            ->orderByDesc('version');

        $page = $query->paginate((int) ($data['per_page'] ?? 25), ['*'], 'page', (int) ($data['page'] ?? 1));

        // The deals list's shape: rows in `data`, the metadata beside them.
        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn (Proposal $p) => $this->presenter->adminRow($p))->values(),
            'pagination' => [
                'total' => $page->total(),
                'per_page' => $page->perPage(),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
            ],
        ]);
    }

    public function forDeal(Request $request, string $dealId): JsonResponse
    {
        $deal = Deal::query()->findOrFail($dealId);
        $this->access->assertRead($this->admin($request), $deal);

        $proposals = Proposal::query()->with('deal.contact')->where('deal_id', $deal->id)
            ->orderByDesc('created_at')->orderByDesc('version')->get();

        return response()->json(['success' => true, 'data' => $proposals->map(fn (Proposal $p) => $this->presenter->adminRow($p))->values()]);
    }

    public function store(Request $request, string $dealId): JsonResponse
    {
        $deal = Deal::query()->with('contact')->findOrFail($dealId);
        $this->access->assertManage($this->admin($request), $deal);

        $data = $request->validate([
            'title' => ['sometimes', 'nullable', 'string', 'max:160'],
            ...$this->headerRules(),
        ]);

        $proposal = $this->manage->create($deal, $data, $this->admin($request));

        return $this->one($request, $proposal, 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $proposal = $this->proposal($id);
        $this->access->assertRead($this->admin($request), $proposal->deal);

        return $this->one($request, $proposal);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $proposal = $this->proposal($id);
        $this->access->assertManage($this->admin($request), $proposal->deal);

        $data = $request->validate([
            'title' => ['sometimes', 'string', 'min:1', 'max:160'],
            ...$this->headerRules(),
            'tax_rate' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'payment_terms' => ['sometimes', 'array'],
            ...PaymentTerms::rules('payment_terms.'),
            'terms' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'lines' => ['sometimes', 'array', 'max:'.self::MAX_LINES],
            'lines.*.id' => ['sometimes', 'nullable', 'string'],
            'lines.*.kind' => ['required_with:lines', Rule::in(ProposalLine::KINDS)],
            'lines.*.ref' => ['sometimes', 'nullable', 'string', 'max:64'],
            'lines.*.description' => ['required_with:lines', 'string', 'min:1', 'max:300'],
            'lines.*.quantity' => ['sometimes', 'numeric', 'min:0', 'max:99999.99', 'decimal:0,2'],
            'lines.*.per_guest' => ['sometimes', 'boolean'],
            'lines.*.unit_price' => ['required_with:lines', ...self::MONEY],
        ]);

        return $this->one($request, $this->manage->update($proposal, $data));
    }

    /** The PDF as it would be sent now, not stored. */
    public function preview(Request $request, string $id): Response
    {
        $proposal = $this->proposal($id);
        $this->access->assertRead($this->admin($request), $proposal->deal);

        return response($this->document->render($proposal), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$this->document->fileName($proposal).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function send(Request $request, string $id, SendProposalUseCase $send): JsonResponse
    {
        $proposal = $this->proposal($id);
        $this->access->assertManage($this->admin($request), $proposal->deal);

        return $this->one($request, $send->execute($proposal, $this->admin($request)));
    }

    public function newVersion(Request $request, string $id): JsonResponse
    {
        $proposal = $this->proposal($id);
        $this->access->assertManage($this->admin($request), $proposal->deal);

        return $this->one($request, $this->manage->newVersion($proposal, $this->admin($request)), 201);
    }

    public function withdraw(Request $request, string $id): JsonResponse
    {
        $proposal = $this->proposal($id);
        $this->access->assertManage($this->admin($request), $proposal->deal);

        return $this->one($request, $this->manage->withdraw($proposal));
    }

    /** An acceptance on paper or by phone, recorded by staff (§1.4): the same effects. */
    public function recordAcceptance(Request $request, string $id, AcceptProposalUseCase $accept): JsonResponse
    {
        $proposal = $this->proposal($id);
        $this->access->assertManage($this->admin($request), $proposal->deal);

        $data = $request->validate([
            'signer_name' => ['required', 'string', 'min:1', 'max:160'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $accepted = $accept->execute($proposal, [
            'via' => ProposalAcceptance::VIA_STAFF,
            'signer_name' => $data['signer_name'],
            'note' => $data['note'] ?? null,
            'admin' => $this->admin($request),
        ]);

        return $this->one($request, $accepted);
    }

    public function pdf(Request $request, string $id): Response
    {
        return $this->file($request, $id, false);
    }

    public function signedPdf(Request $request, string $id): Response
    {
        return $this->file($request, $id, true);
    }

    private function file(Request $request, string $id, bool $signed): Response
    {
        $proposal = $this->proposal($id);
        $this->access->assertRead($this->admin($request), $proposal->deal);

        $file = $signed ? $this->document->signed($proposal) : $this->document->file($proposal, 'pdf');
        abort_if($file === null, 404);

        return $this->document->stream($file, $this->document->fileName($proposal, $signed));
    }

    private function one(Request $request, Proposal $proposal, int $status = 200): JsonResponse
    {
        $proposal = $proposal->fresh(['deal.contact', 'resource', 'booking', 'lines', 'acceptance']);
        $admin = $this->admin($request);
        $manage = $this->access->canManage($admin, $proposal->deal);
        $state = $proposal->effectiveState();

        return response()->json(['success' => true, 'data' => $this->presenter->admin($proposal, [
            'edit' => $manage && $state === Proposal::DRAFT,
            // True for a draft whatever the contact: the send itself says
            // (422) what is missing, a line or a way to reach the person.
            'send' => $manage && $state === Proposal::DRAFT,
            'withdraw' => $manage && $proposal->state === Proposal::SENT,
            'record_acceptance' => $manage && $state === Proposal::SENT,
            'new_version' => $manage && in_array($proposal->state, [Proposal::SENT, Proposal::ACCEPTED, Proposal::DECLINED], true),
        ])], $status);
    }

    /** @return array<string, array<int, mixed>> */
    private function headerRules(): array
    {
        return [
            'valid_until' => ['sometimes', 'date_format:Y-m-d'],
            'resource_id' => ['sometimes', 'nullable', 'string', Rule::exists('resources', 'id')->where('is_active', true)],
            'starts_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'guests_estimate' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:99999'],
        ];
    }

    private function proposal(string $id): Proposal
    {
        return Proposal::query()->with('deal.contact')->findOrFail($id);
    }

    private function admin(Request $request): Admin
    {
        return $request->user();
    }
}
