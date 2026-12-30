<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\RegistrationHoldReason;
use App\Jobs\ProcessUserRemoteRegistration;
use App\Models\UserRemoteRegistration;

/**
 * Retries signups held for capacity, oldest first. RegistrationGate checks the
 * caps again, so those that still don't fit simply stay held.
 */
class ReleaseHeldRegistrationsCommand extends BaseCommand
{
    protected $signature = 'polydock:release-held-registrations {--limit=50 : Most registrations to retry per run}';

    protected $description = 'Retry trial signups that were held because a cap was reached';

    public function handle(): int
    {
        $registrations = UserRemoteRegistration::query()
            ->held()
            ->whereIn('held_reason', RegistrationHoldReason::releasedAutomatically())
            ->orderBy('held_at')
            ->orderBy('id')
            ->limit((int) $this->option('limit'))
            ->get();

        foreach ($registrations as $registration) {
            ProcessUserRemoteRegistration::dispatch($registration);
        }

        $this->info("Retrying {$registrations->count()} held registration(s).");

        return self::SUCCESS;
    }
}
