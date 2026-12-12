<?php

namespace App\Http\Controllers\Api\Admin;

use App\Application\Services\AdminFactory;
use App\Application\UseCases\Admin\Authorization\AuthorizeActionUseCase;
use App\Application\UseCases\Platform\PublicProfileUseCase;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The business's public profile in the platform's directory
 * (root docs/29 §5.6). Read with `setting-read`, written with
 * `setting-update` — the permissions that guard the tenant's settings.
 * Logo and colour are the theme's, read-only here.
 */
class PublicProfileController extends Controller
{
    public function __construct(
        private AuthorizeActionUseCase $authorize,
        private PublicProfileUseCase $profile,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'setting-read');

        return response()->json(['success' => true, 'data' => $this->profile->current()]);
    }

    public function update(Request $request): JsonResponse
    {
        $this->authorize->execute(AdminFactory::createFromModel($request->user()), 'setting-update');

        $data = $request->validate([
            'listed' => ['required', 'boolean'],
            'name' => ['required', 'string', 'max:120'],
            'kind' => ['sometimes', 'nullable', 'string', 'max:64'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'city' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);

        return response()->json(['success' => true, 'data' => $this->profile->save($data, (string) $request->user()->id)]);
    }
}
