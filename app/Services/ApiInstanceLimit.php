<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\RegistrationLimits;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\SlackAlerts\Facades\SlackAlert;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Caps how many instances one API token may create in 24 hours, so a leaked
 * token can't flood the shared clusters.
 */
class ApiInstanceLimit
{
    private const int ALERT_INTERVAL_SECONDS = 6 * 3600;

    public static function for(Request $request): Limit
    {
        $cap = RegistrationLimits::current()->effective('api_instance_daily_cap');

        if ($cap < 1) {
            return Limit::none();
        }

        $user = $request->user();
        $token = $user instanceof User ? $user->currentAccessToken() : null;
        [$key, $name] = $token instanceof PersonalAccessToken
            ? ["token:{$token->id}", $token->name]
            : ["ip:{$request->ip()}", 'no token'];

        // ponytail: only created instances count, so parallel requests can go a
        // few over the cap. Count up front if that ever matters.
        return Limit::perDay($cap)
            ->by($key)
            ->after(fn (SymfonyResponse $response): bool => $response->isSuccessful())
            ->response(function (Request $request, array $headers) use ($key, $name, $cap): JsonResponse {
                self::alert($key, $name, $cap);

                return response()->json([
                    'message' => 'This API token has reached its limit for new instances. Try again later.',
                ], Response::HTTP_TOO_MANY_REQUESTS, $headers);
            });
    }

    private static function alert(string $key, string $name, int $cap): void
    {
        Log::warning('API instance cap reached', ['key' => $key, 'name' => $name, 'cap' => $cap]);

        if (blank(config('slack-alerts.webhook_urls.default'))
            || ! Cache::add("api-instance-cap-alert:{$key}", true, self::ALERT_INTERVAL_SECONDS)) {
            return;
        }

        try {
            SlackAlert::message(":warning: API token \"{$name}\" reached its cap of {$cap} new instances in 24 hours. Further requests are refused. If this is unexpected, revoke the token.");
        } catch (\Throwable $e) {
            Log::error('Could not send the API instance cap alert', ['error' => $e->getMessage()]);
        }
    }
}
