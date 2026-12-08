<?php

namespace App\Http\Controllers\Api\Admin;

use App\Application\UseCases\AgentAction\DecideAgentActionUseCase;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The cards under the AI helper's replies: read one, confirm it, cancel it,
 * or see the PDF it would create. Nothing here is reachable for a proposal
 * made for someone else (404), and confirming is a write, so a read-only
 * support session is refused by ImpersonationGuard before it gets here.
 */
class AgentActionController extends Controller
{
    public function __construct(private DecideAgentActionUseCase $decide) {}

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->decide->show($id, $request->user())]);
    }

    public function confirm(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'secrets' => ['sometimes', 'array'],
            'secrets.*' => ['nullable', 'string', 'max:255'],
            // Required (as true) for an update or a delete: see DecideAgentActionUseCase.
            'acknowledge_irreversible' => ['sometimes', 'boolean'],
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->decide->confirm(
                $id,
                $request->user(),
                $data['secrets'] ?? [],
                (bool) ($data['acknowledge_irreversible'] ?? false),
            ),
        ]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->decide->cancel($id, $request->user())]);
    }

    public function preview(Request $request, string $id): Response|JsonResponse
    {
        $pdf = $this->decide->preview($id, $request->user());

        if ($pdf === null) {
            return response()->json(['success' => false, 'message' => 'This proposal has no preview.'], 404);
        }

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="preview.pdf"',
            'Cache-Control' => 'no-store',
        ]);
    }
}
