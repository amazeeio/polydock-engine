<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum RegistrationHoldReason: string implements HasLabel
{
    case PAUSED = 'paused';
    case DAILY_CAP = 'daily_cap';
    case WEEKLY_CAP = 'weekly_cap';
    case TOKEN_DAILY_CAP = 'token_daily_cap';
    case TOKEN_WEEKLY_CAP = 'token_weekly_cap';
    case BUSY = 'busy';
    case LOOKALIKE = 'lookalike';
    case TOKEN_REVOKED = 'token_revoked';

    public function getLabel(): string
    {
        return match ($this) {
            self::PAUSED => 'Signups are paused',
            self::DAILY_CAP => 'Daily cap reached',
            self::WEEKLY_CAP => 'Weekly cap reached',
            self::TOKEN_DAILY_CAP => 'Integration daily cap reached',
            self::TOKEN_WEEKLY_CAP => 'Integration weekly cap reached',
            self::BUSY => 'Checks timed out',
            self::LOOKALIKE => 'Looks like a repeat signup',
            self::TOKEN_REVOKED => 'Integration token revoked',
        };
    }

    /**
     * Capacity holds clear by themselves; suspicious ones wait for an admin.
     *
     * @return list<self>
     */
    public static function releasedAutomatically(): array
    {
        return [
            self::PAUSED,
            self::DAILY_CAP,
            self::WEEKLY_CAP,
            self::TOKEN_DAILY_CAP,
            self::TOKEN_WEEKLY_CAP,
            self::BUSY,
        ];
    }
}
