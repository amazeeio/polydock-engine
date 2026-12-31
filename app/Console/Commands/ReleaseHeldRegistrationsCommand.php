<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\RegistrationHoldReason;
use App\Enums\UserRemoteRegistrationStatusEnum;
use App\Jobs\ProcessUserRemoteRegistration;
use App\Models\UserRemoteRegistration;
use App\Services\RegistrationGate;
use Illuminate\Database\Eloquent\Builder;

/**
 * Admits signups held for capacity, oldest first. The gate runs here, one
 * signup at a time, because queue workers would not keep the order. Every
 * waiting signup is checked, so one full integration can't block the others.
 */
class ReleaseHeldRegistrationsCommand extends BaseCommand
{
    protected $signature = 'polydock:release-held-registrations';

    protected $description = 'Admit trial signups that were held because a cap was reached, and retry interrupted ones';

    public function handle(RegistrationGate $gate): int
    {
        $released = 0;

        UserRemoteRegistration::query()
            ->held()
            ->where(fn (Builder $query): Builder => $query
                ->whereIn('held_reason', RegistrationHoldReason::releasedAutomatically())
                ->orWhereNotNull('approved_at'))
            ->eachById(function (UserRemoteRegistration $registration) use ($gate, &$released): void {
                if ($gate->admit($registration)) {
                    ProcessUserRemoteRegistration::dispatch($registration);
                    $released++;
                }
            });

        $retried = $this->retryInterrupted();

        $this->info("Released {$released} held and retried {$retried} interrupted registration(s).");

        return self::SUCCESS;
    }

    /**
     * Admitted signups whose worker died before the instance was created. Only
     * for a day, so one that always crashes isn't retried forever.
     */
    private function retryInterrupted(): int
    {
        $interrupted = UserRemoteRegistration::query()
            ->where('status', UserRemoteRegistrationStatusEnum::PENDING)
            ->whereNull('polydock_app_instance_id')
            ->whereBetween('admitted_at', [
                now()->subDay(),
                now()->subSeconds(ProcessUserRemoteRegistration::LOCK_SECONDS),
            ])
            ->get();

        foreach ($interrupted as $registration) {
            ProcessUserRemoteRegistration::dispatch($registration);
        }

        return $interrupted->count();
    }
}
