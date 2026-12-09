<?php

namespace App\Application\DataTransfer;

use App\Models\Admin;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Runs a piece of a job as the person who asked for it.
 *
 * A queued job has nobody signed in, and two things in this codebase read
 * the actor from Auth rather than from an argument: HasAuditLog (which
 * records nothing at all without one) and the appointment status history
 * (which would write a null actor). An import is somebody's act, fifty
 * thousand times over, and the trail must say whose.
 *
 * During a GodAdmin support session the token that started the step carried
 * `impersonated_by`. A transient token with the same marker is attached, so
 * HasAuditLog stamps every record with the operator exactly as it would
 * have in the request — the trail must never say the tenant's admin did
 * something an operator did.
 *
 * Whatever was signed in before is put back afterwards: a worker is
 * long-lived, and under the test suite's sync queue the "job" runs inside
 * the very request that dispatched it.
 */
final class ActAsAdmin
{
    public static function run(Admin $admin, ?string $impersonatedBy, callable $callback): mixed
    {
        $previous = Auth::hasUser() ? Auth::user() : null;

        if ($impersonatedBy !== null) {
            $token = new PersonalAccessToken;
            $token->forceFill(['impersonated_by' => $impersonatedBy]);
            $admin->withAccessToken($token);
        }

        Auth::setUser($admin);

        try {
            return $callback();
        } finally {
            if ($previous !== null) {
                Auth::setUser($previous);
            } else {
                Auth::forgetUser();
            }
        }
    }

    /** The operator behind the current request's token, if it is a support session. */
    public static function impersonatorOf(?Admin $admin): ?string
    {
        $token = $admin?->currentAccessToken();

        return $token && ($token->impersonated_by ?? null) ? (string) $token->impersonated_by : null;
    }
}
