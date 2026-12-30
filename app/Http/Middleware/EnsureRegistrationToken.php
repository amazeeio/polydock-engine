<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureRegistrationToken
{
    public const string ABILITY = 'registrations.create';

    public const string TOKEN_ATTRIBUTE = 'registration_token';

    /**
     * Require an integration's API token on the registration endpoint, and
     * expose it to the controller so the signup can be traced to its source.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('sanctum');
        $token = $user instanceof User ? $user->currentAccessToken() : null;

        if (! $token instanceof PersonalAccessToken) {
            if (config('polydock.registration.require_token') === false) {
                return $next($request);
            }

            return response()->json([
                'message' => 'API token is required.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        if (! $token->can(self::ABILITY)) {
            return response()->json([
                'message' => 'Token does not have the required '.self::ABILITY.' ability.',
            ], Response::HTTP_FORBIDDEN);
        }

        $request->attributes->set(self::TOKEN_ATTRIBUTE, $token);

        return $next($request);
    }
}
