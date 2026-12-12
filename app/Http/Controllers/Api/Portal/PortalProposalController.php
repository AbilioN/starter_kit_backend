<?php

namespace App\Http\Controllers\Api\Portal;

use App\Application\Portal\PortalClient;
use App\Application\Proposals\ProposalDocument;
use App\Application\Proposals\ProposalPresenter;
use App\Application\UseCases\Proposals\AcceptProposalUseCase;
use App\Application\UseCases\Proposals\DeclineProposalUseCase;
use App\Http\Controllers\Controller;
use App\Models\Proposal;
use App\Models\ProposalAcceptance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A person's proposals in the portal (root docs/32 §5.2), for a client and
 * for a prospect alike. Self-scoped: only the proposals of this contact's
 * deals, never a draft and never a withdrawn one — anything else is a 404,
 * the same as one that does not exist.
 */
class PortalProposalController extends Controller
{
    public function __construct(
        private ProposalPresenter $presenter,
        private ProposalDocument $document,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $proposals = self::visible($this->client($request))
            ->orderByDesc('sent_at')
            ->orderByDesc('version')
            ->get();

        return response()->json($proposals->map(fn (Proposal $p) => $this->presenter->portalRow($p))->values());
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json($this->presenter->portal($this->proposal($request, $id)));
    }

    public function pdf(Request $request, string $id): Response
    {
        $proposal = $this->proposal($request, $id);
        $file = $this->document->file($proposal, 'pdf');
        abort_if($file === null, 404);

        return $this->document->stream($file, $this->document->fileName($proposal));
    }

    public function signedPdf(Request $request, string $id): Response
    {
        $proposal = $this->proposal($request, $id);
        $file = $proposal->state === Proposal::ACCEPTED ? $this->document->signed($proposal) : null;
        abort_if($file === null, 404);

        return $this->document->stream($file, $this->document->fileName($proposal, true));
    }

    /** Accepting is signing (§1): the full name, "I have read and accept", and the document they read. */
    public function accept(Request $request, string $id, AcceptProposalUseCase $accept): JsonResponse
    {
        $client = $this->client($request);
        $proposal = $this->proposal($request, $id);

        $data = $request->validate([
            'signer_name' => ['required', 'string', 'min:1', 'max:160'],
            'agree' => ['required', 'accepted'],
            'document_sha256' => ['required', 'string', 'size:64'],
        ]);

        $accepted = $accept->execute($proposal, [
            'via' => ProposalAcceptance::VIA_PORTAL,
            'signer_name' => $data['signer_name'],
            'document_sha256' => strtolower($data['document_sha256']),
            'platform_account_id' => $client->contact->platform_account_id,
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json([
            ...$this->presenter->portal($accepted),
            'relationship' => AcceptProposalUseCase::relationship($client->contact),
        ]);
    }

    public function decline(Request $request, string $id, DeclineProposalUseCase $decline): JsonResponse
    {
        $proposal = $this->proposal($request, $id);

        $data = $request->validate([
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        return response()->json($this->presenter->portal($decline->execute($proposal, $data['reason'] ?? null)));
    }

    /** What the person may see: their deals' proposals, neither drafts nor withdrawn ones. */
    public static function visible(PortalClient $client): Builder
    {
        return Proposal::query()
            ->whereIn('deal_id', $client->contact->deals()->select('id'))
            ->whereNotIn('state', [Proposal::DRAFT, Proposal::WITHDRAWN]);
    }

    private function proposal(Request $request, string $id): Proposal
    {
        $proposal = self::visible($this->client($request))->whereKey($id)->first();

        if ($proposal === null) {
            throw new ModelNotFoundException;
        }

        return $proposal;
    }

    private function client(Request $request): PortalClient
    {
        return $request->attributes->get(PortalClient::class);
    }
}
