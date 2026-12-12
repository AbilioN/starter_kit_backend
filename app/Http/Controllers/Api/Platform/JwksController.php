<?php

namespace App\Http\Controllers\Api\Platform;

use App\Domain\Services\PlatformSignerInterface;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * The CRM's public keys, for the platform to verify webhooks with
 * (root docs/29 §3). Tenant-less and public, like /api/health: the key is
 * the installation's, not a tenant's.
 */
class JwksController extends Controller
{
    public function __invoke(PlatformSignerInterface $signer): JsonResponse
    {
        return response()->json($signer->jwks())
            ->header('Cache-Control', 'public, max-age=600');
    }
}
