<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\RegistrationHoldReason;
use App\Enums\UserRemoteRegistrationStatusEnum;
use App\Jobs\ProcessUserRemoteRegistration;
use App\Models\RegistrationLimits;
use App\Models\UserRemoteRegistration;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\SlackAlerts\Facades\SlackAlert;

/**
 * Decides whether a trial signup may provision an instance now. Signups over a
 * cap, or that look like a repeat of an earlier one, are held, never dropped.
 *
 * A held registration keeps the status "pending", so existing API clients keep
 * working; result_data.result_type "trial_delayed" and the message tell them why.
 */
class RegistrationGate
{
    public const string DELAYED_RESULT_TYPE = 'trial_delayed';

    /** The same for every reason, so bots don't learn what gave them away. */
    public const string DELAYED_MESSAGE = 'Thanks for signing up. We are receiving more requests than usual, so your trial will take longer to set up. This can take a few days. We will email you when it is ready. You do not need to sign up again.';

    private const string LOCK = 'registration-gate';

    private const int ALERT_INTERVAL_SECONDS = 6 * 3600;

    /** Shorter names than this are too common to compare without their digits. */
    private const int MIN_LOOKALIKE_LETTERS = 5;

    /**
     * True when the caller may provision the trial. Stays true for an admitted
     * signup until its instance exists, so an interrupted job can be retried.
     */
    public function admit(UserRemoteRegistration $registration): bool
    {
        try {
            // Serialized: parallel workers would otherwise all see room under the cap.
            return (bool) Cache::lock(self::LOCK, 30)->block(20, fn (): bool => $this->decide($registration));
        } catch (LockTimeoutException) {
            $this->hold($registration, RegistrationHoldReason::BUSY);

            return false;
        }
    }

    /**
     * Let a held registration through, regardless of caps.
     */
    public function approve(UserRemoteRegistration $registration): void
    {
        $registration->refresh();

        if (! $registration->isHeld()) {
            return;
        }

        $registration->approved_at = now();
        $registration->save();

        ProcessUserRemoteRegistration::dispatch($registration);
    }

    public function reject(UserRemoteRegistration $registration): void
    {
        Cache::lock(self::LOCK, 30)->block(20, function () use ($registration): void {
            $registration->refresh();

            if (! $registration->isHeld()) {
                return;
            }

            $registration->held_at = null;
            $registration->setResultValue('result_type', 'registration_failed');
            $registration->setResultValue('message', 'We could not approve this trial request.');
            $registration->status = UserRemoteRegistrationStatusEnum::FAILED;
            $registration->save();
        });
    }

    private function decide(UserRemoteRegistration $registration): bool
    {
        $registration->refresh();

        if (
            $registration->status !== UserRemoteRegistrationStatusEnum::PENDING
            || $registration->polydock_app_instance_id !== null
        ) {
            Log::info('Registration was already handled', ['registration_id' => $registration->id]);

            return false;
        }

        // Admitted before, but the job was interrupted: it already has its slot.
        if ($registration->admitted_at !== null) {
            return true;
        }

        $reason = $registration->approved_at === null ? $this->holdReason($registration) : null;

        if ($reason instanceof RegistrationHoldReason) {
            $this->hold($registration, $reason);

            return false;
        }

        $registration->admitted_at = now();
        $registration->held_at = null;
        $registration->held_reason = null;
        $registration->save();

        return true;
    }

    private function holdReason(UserRemoteRegistration $registration): ?RegistrationHoldReason
    {
        $limits = RegistrationLimits::current();

        if ($limits->signups_paused) {
            return RegistrationHoldReason::PAUSED;
        }

        if ($this->looksLikeRepeat($registration)) {
            return RegistrationHoldReason::LOOKALIKE;
        }

        if ($registration->api_token_id !== null) {
            $token = PersonalAccessToken::query()->find($registration->api_token_id);

            if ($token === null) {
                return RegistrationHoldReason::TOKEN_REVOKED;
            }

            // Signups held by a pause came first, so they count as waiting too.
            $tokenReasons = [RegistrationHoldReason::PAUSED, RegistrationHoldReason::TOKEN_DAILY_CAP, RegistrationHoldReason::TOKEN_WEEKLY_CAP];

            if ($this->capReached($token->getAttribute('daily_registration_cap'), now()->subDay(), $registration, $tokenReasons, $registration->api_token_id)) {
                return RegistrationHoldReason::TOKEN_DAILY_CAP;
            }

            if ($this->capReached($token->getAttribute('weekly_registration_cap'), now()->subWeek(), $registration, $tokenReasons, $registration->api_token_id)) {
                return RegistrationHoldReason::TOKEN_WEEKLY_CAP;
            }
        }

        $systemReasons = [RegistrationHoldReason::PAUSED, RegistrationHoldReason::DAILY_CAP, RegistrationHoldReason::WEEKLY_CAP];

        if ($this->capReached($limits->effective('daily_cap'), now()->subDay(), $registration, $systemReasons)) {
            return RegistrationHoldReason::DAILY_CAP;
        }

        if ($this->capReached($limits->effective('weekly_cap'), now()->subWeek(), $registration, $systemReasons)) {
            return RegistrationHoldReason::WEEKLY_CAP;
        }

        return null;
    }

    /**
     * Whether the cap leaves no room for this signup. Older signups waiting for
     * the same cap count too, so a newer one can't take their place. An empty
     * or zero cap means unlimited.
     *
     * @param  list<RegistrationHoldReason>  $waitingReasons
     */
    private function capReached(
        mixed $cap,
        Carbon $since,
        UserRemoteRegistration $registration,
        array $waitingReasons,
        ?int $apiTokenId = null,
    ): bool {
        if (! is_numeric($cap) || (int) $cap < 1) {
            return false;
        }

        $scoped = fn () => UserRemoteRegistration::query()
            ->when($apiTokenId !== null, fn ($query) => $query->where('api_token_id', $apiTokenId));

        $admitted = $scoped()->where('admitted_at', '>=', $since)->count();
        $waitingBefore = $scoped()
            ->held()
            ->whereNull('approved_at')
            ->whereIn('held_reason', $waitingReasons)
            ->where('id', '<', $registration->id)
            ->count();

        return $admitted + $waitingBefore >= (int) $cap;
    }

    /**
     * Whether a recently admitted signup used a different email address but the
     * same name, or an address that differs only in digits and punctuation.
     */
    private function looksLikeRepeat(UserRemoteRegistration $registration): bool
    {
        $days = RegistrationLimits::current()->effective('lookalike_days');

        if ($days < 1) {
            return false;
        }

        $email = mb_strtolower(trim($registration->email));
        $skeleton = $this->emailSkeleton($email);
        $name = $this->fullName($registration);

        // ponytail: compares in PHP; the caps keep this list short. Store the
        // skeleton in an indexed column if signups reach thousands a month.
        return UserRemoteRegistration::query()
            ->where('admitted_at', '>=', now()->subDays($days))
            ->get(['id', 'email', 'request_data'])
            ->contains(function (UserRemoteRegistration $other) use ($email, $skeleton, $name): bool {
                $otherEmail = mb_strtolower(trim($other->email));

                if ($otherEmail === $email) {
                    return false;
                }

                return ($skeleton !== null && $skeleton === $this->emailSkeleton($otherEmail))
                    || ($name !== '' && $name === $this->fullName($other));
            });
    }

    /**
     * "jane.doe+x@gmail.com" and "janedoe77@gmail.com" both become "janedoe@gmail.com".
     */
    private function emailSkeleton(string $email): ?string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
        $letters = (string) preg_replace('/[^\p{L}]+/u', '', explode('+', $local)[0]);

        if (mb_strlen($letters) < self::MIN_LOOKALIKE_LETTERS) {
            return null;
        }

        return $letters.'@'.($domain === 'googlemail.com' ? 'gmail.com' : $domain);
    }

    private function fullName(UserRemoteRegistration $registration): string
    {
        $parts = array_filter(
            [$registration->getRequestValue('first_name'), $registration->getRequestValue('last_name')],
            is_string(...),
        );

        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', implode(' ', $parts))));
    }

    private function hold(UserRemoteRegistration $registration, RegistrationHoldReason $reason): void
    {
        $isNew = $registration->held_at === null;

        $registration->held_at ??= now();
        $registration->held_reason = $reason;
        $registration->setResultValue('result_type', self::DELAYED_RESULT_TYPE);
        $registration->setResultValue('message', self::DELAYED_MESSAGE);
        $registration->save();

        if (! $isNew) {
            return;
        }

        Log::warning('Holding registration', [
            'registration_id' => $registration->id,
            'reason' => $reason->value,
            'source' => $registration->source,
        ]);

        $this->alert($registration, $reason);
    }

    /**
     * One Slack alert per reason and source every few hours: a flood of
     * signups must not become a flood of alerts. Never blocks the hold.
     */
    private function alert(UserRemoteRegistration $registration, RegistrationHoldReason $reason): void
    {
        if (blank(config('slack-alerts.webhook_urls.default'))) {
            return;
        }

        try {
            $key = "registration-held-alert:{$reason->value}:".sha1((string) $registration->source);

            if (! Cache::add($key, true, self::ALERT_INTERVAL_SECONDS)) {
                return;
            }

            SlackAlert::message(sprintf(
                ':warning: Trial signups are being held: %s. Source: %s. Waiting: %d. Review them: %s',
                $reason->getLabel(),
                $registration->source ?? 'unknown',
                UserRemoteRegistration::query()->held()->count(),
                route('filament.admin.resources.user-remote-registrations.index'),
            ));
        } catch (\Throwable $e) {
            Log::error('Could not send the held registration alert', ['error' => $e->getMessage()]);
        }
    }
}
