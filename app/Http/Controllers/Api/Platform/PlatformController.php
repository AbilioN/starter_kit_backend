<?php

namespace App\Http\Controllers\Api\Platform;

use App\Application\Platform\PlatformIdempotency;
use App\Application\UseCases\Platform\LinkPlatformAccountUseCase;
use App\Application\UseCases\Platform\PublicProfileUseCase;
use App\Application\UseCases\Platform\ReceiveInquiryUseCase;
use App\Domain\Platform\PlatformRequestException;
use App\Domain\Platform\PlatformToken;
use App\Domain\Platform\PlatformTokenException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * What the platform's server calls (root docs/29 §5.2), behind
 * `platform.server`: a signed, single-use server token for this tenant.
 *
 * Answers are the bare shapes docs/29 lists (no `{ success, data }`), and
 * refusals are `{ message, code }`.
 */
class PlatformController extends Controller
{
    public function __construct(
        private ReceiveInquiryUseCase $inquiries,
        private LinkPlatformAccountUseCase $links,
        private PublicProfileUseCase $profile,
        private PlatformIdempotency $idempotency,
    ) {}

    /** A person wrote from the directory: a contact (found or new), a deal, the message. */
    public function inquiry(Request $request): JsonResponse
    {
        $token = $this->token($request);

        if ($token->subject === null) {
            throw new PlatformTokenException('subject_required');
        }

        $key = trim((string) $request->header('Idempotency-Key', ''));

        if ($key === '' || mb_strlen($key) > 255) {
            throw new PlatformRequestException('idempotency_key_required', 422);
        }

        // The platform may send a regional tag (`pt-PT`); the CRM keeps a
        // language (`pt`). One this installation does not speak is dropped:
        // it is never a reason to refuse someone's message.
        $locale = strtolower((string) strtok((string) $request->input('locale', ''), '-_'));
        $request->merge(['locale' => in_array($locale, config('app.available_locales', ['en']), true) ? $locale : null]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'message' => ['required', 'string', 'min:1', 'max:2000'],
            'locale' => ['nullable', Rule::in(config('app.available_locales', ['en']))],
        ]);

        // Scoped to the account: a key one person's client chose can never
        // replay another person's answer.
        [$body, $status] = $this->idempotency->remember(
            'inquiries|'.$token->subject,
            $key,
            fn () => [$this->inquiries->execute($token->subject, $data), 201],
        );

        return response()->json($body, $status);
    }

    /** An invitation accepted: the account is attached to the contact. */
    public function link(Request $request, string $ref): JsonResponse
    {
        $this->token($request);

        $data = $request->validate([
            'platform_account_id' => ['required', 'string', 'max:64'],
            'invitation_id' => ['required', 'string', 'max:64'],
        ]);

        return response()->json($this->links->execute($ref, $data['platform_account_id'], $data['invitation_id']));
    }

    /** The public profile, or 404 when the business is not listed. */
    public function profile(Request $request): JsonResponse
    {
        $this->token($request);

        return response()->json($this->profile->listed() ?? throw new PlatformRequestException('not_listed', 404));
    }

    private function token(Request $request): PlatformToken
    {
        return $request->attributes->get('platform_token');
    }
}
