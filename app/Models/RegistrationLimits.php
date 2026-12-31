<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * System-wide signup limits set in the admin panel. A single row: an empty
 * value falls back to config('polydock.registration'), and 0 turns a limit off.
 *
 * @property int|null $daily_cap
 * @property int|null $weekly_cap
 * @property int|null $lookalike_days
 * @property int|null $api_instance_daily_cap
 * @property bool $signups_paused
 */
class RegistrationLimits extends Model
{
    public $incrementing = false;

    protected $table = 'registration_limits';

    protected $fillable = ['id', 'daily_cap', 'weekly_cap', 'lookalike_days', 'api_instance_daily_cap', 'signups_paused'];

    protected $attributes = ['signups_paused' => false];

    public static function current(): self
    {
        return self::query()->firstOrNew(['id' => 1]);
    }

    /**
     * @param  'daily_cap'|'weekly_cap'|'lookalike_days'|'api_instance_daily_cap'  $limit
     */
    public function effective(string $limit): int
    {
        $value = $this->getAttribute($limit) ?? self::default($limit);

        return is_numeric($value) ? (int) $value : 0;
    }

    public static function default(string $limit): mixed
    {
        return config("polydock.registration.{$limit}");
    }

    #[\Override]
    protected function casts(): array
    {
        return [
            'daily_cap' => 'integer',
            'weekly_cap' => 'integer',
            'lookalike_days' => 'integer',
            'api_instance_daily_cap' => 'integer',
            'signups_paused' => 'boolean',
        ];
    }
}
