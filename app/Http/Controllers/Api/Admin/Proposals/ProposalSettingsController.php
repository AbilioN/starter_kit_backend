<?php

namespace App\Http\Controllers\Api\Admin\Proposals;

use App\Application\Proposals\PaymentTerms;
use App\Application\Proposals\ProposalSettings;
use App\Application\Services\AdminFactory;
use App\Application\Services\TenantLocales;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Settings > Proposals (root docs/32 §5.3): the number prefix, the default
 * validity, the default payment terms and the default terms per language.
 * Read with `setting-read`, written with `setting-update`.
 */
class ProposalSettingsController extends Controller
{
    public function __construct(
        private AuthorizeActionUseCase $authorize,
        private ProposalSettings $settings,
        private TenantLocales $locales,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'setting-read');

        return $this->answer();
    }

    public function update(Request $request): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'setting-update');

        $data = $request->validate([
            'number_prefix' => ['sometimes', 'string', 'regex:/^[A-Za-z0-9]{1,10}$/'],
            'default_validity_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'default_payment_terms' => ['sometimes', 'array'],
            ...PaymentTerms::rules('default_payment_terms.'),
            'default_terms' => ['sometimes', 'array'],
            'default_terms.*' => ['nullable', 'string', 'max:20000'],
        ]);

        $this->settings->save($data);

        return $this->answer();
    }

    private function answer(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => [
            ...$this->settings->toArray(),
            // The languages the terms may be written in, for the editor's tabs.
            'locales' => $this->locales->forAuthoring(),
        ]]);
    }
}
