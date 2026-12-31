<?php

namespace App\Models;

use App\Enums\RegistrationHoldReason;
use App\Enums\UserRemoteRegistrationStatusEnum;
use App\Enums\UserRemoteRegistrationType;
use App\Events\UserRemoteRegistrationCreated;
use App\Events\UserRemoteRegistrationStatusChanged;
use App\Support\SensitiveDataRedactor;
use App\Traits\HasWebhookSensitiveData;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Override;

/**
 * @property Carbon|null $admitted_at
 * @property Carbon|null $held_at
 * @property Carbon|null $approved_at
 * @property RegistrationHoldReason|null $held_reason
 * @property int|null $api_token_id
 * @property string|null $source
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property-read User|null $user
 * @property-read UserGroup|null $userGroup
 * @property-read PolydockStoreApp|null $storeApp
 * @property-read PolydockAppInstance|null $appInstance
 */
class UserRemoteRegistration extends Model
{
    use HasWebhookSensitiveData;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'email',
        'user_id',
        'user_group_id',
        'polydock_store_app_id',
        'request_data',
        'result_data',
        'status',
        'uuid',
        'type',
        'source',
        'api_token_id',
        'approved_at',
        'ip_address',
        'user_agent',
    ];

    /**
     * Personal data that must not reach the logs through toArray().
     *
     * @var list<string>
     */
    protected $hidden = ['ip_address', 'user_agent'];

    /**
     * The accessors to append to the model's array form.
     *
     * @var list<string>
     */
    protected $appends = [
        'register_only_captures',
        'register_simulate_round_robin',
        'register_simulate_error',
    ];

    /**
     * Boot the model.
     */
    #[Override]
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model): void {
            $model->uuid = (string) Str::uuid();
        });

        static::created(function ($model): void {
            Log::info('User remote registration created', ['registration' => SensitiveDataRedactor::redact($model->toArray())]);
            UserRemoteRegistrationCreated::dispatch($model);
        });

        static::updating(function (UserRemoteRegistration $model): void {
            // If status is changing, fire the event
            if ($model->isDirty('status')) {
                UserRemoteRegistrationStatusChanged::dispatch(
                    $model,
                    $model->getOriginal('status'),
                );
            }
        });
    }

    /**
     * Get the user that the remote registration belongs to.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the user group that the remote registration belongs to.
     *
     * @return BelongsTo<UserGroup, $this>
     */
    public function userGroup(): BelongsTo
    {
        return $this->belongsTo(UserGroup::class);
    }

    /**
     * Get the store app that the remote registration belongs to.
     *
     * @return BelongsTo<PolydockStoreApp, $this>
     */
    public function storeApp(): BelongsTo
    {
        return $this->belongsTo(PolydockStoreApp::class, 'polydock_store_app_id');
    }

    /**
     * Get a value from the request data by key
     *
     * @param  string  $key  The key to look for in the request data
     * @return mixed|null The value if found, null otherwise
     */
    public function getRequestValue(string $key): mixed
    {
        return data_get($this->request_data, $key);
    }

    /**
     * Get a value from the result data by key
     *
     * @param  string  $key  The key to look for in the result data
     * @return mixed|null The value if found, null otherwise
     */
    public function getResultValue(string $key): mixed
    {
        return data_get($this->result_data, $key);
    }

    /**
     * Set a value in the result data by key
     *
     * @param  string  $key  The key to set in the result data
     * @param  mixed  $value  The value to set
     */
    public function setResultValue(string $key, mixed $value): self
    {
        $resultData = $this->result_data ?? [];
        data_set($resultData, $key, $value);
        $this->result_data = $resultData;

        return $this;
    }

    /**
     * Waiting for capacity or for an admin (see App\Services\RegistrationGate).
     */
    public function isHeld(): bool
    {
        return $this->held_at !== null && $this->status === UserRemoteRegistrationStatusEnum::PENDING;
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function held(Builder $query): void
    {
        $query->whereNotNull('held_at')->where('status', UserRemoteRegistrationStatusEnum::PENDING);
    }

    /**
     * Get the route key for the model.
     *
     * @return string
     */
    #[Override]
    public function getRouteKeyName()
    {
        return 'uuid';
    }

    /**
     * Get the register only captures attribute
     */
    public function getRegisterOnlyCapturesAttribute(): bool
    {
        return config('polydock.register_only_captures', false);
    }

    /**
     * Get the register simulate round robin attribute
     */
    public function getRegisterSimulateRoundRobinAttribute(): bool
    {
        return config('polydock.register_simulate_round_robin', false);
    }

    /**
     * Get the register simulate error attribute
     */
    public function getRegisterSimulateErrorAttribute(): bool
    {
        return config('polydock.register_simulate_error', false);
    }

    /**
     * Get the app instance associated with this registration
     *
     * @return BelongsTo<PolydockAppInstance, $this>
     */
    public function appInstance(): BelongsTo
    {
        return $this->belongsTo(PolydockAppInstance::class, 'polydock_app_instance_id');
    }

    /**
     * @return array<string, mixed>
     */
    public function getDataAttribute(): array
    {
        return [
            'request_data' => $this->request_data,
            'result_data' => $this->result_data,
        ];
    }

    /**
     * The attributes that should be cast.
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'status' => UserRemoteRegistrationStatusEnum::class,
            'type' => UserRemoteRegistrationType::class,
            'request_data' => 'array',
            'result_data' => 'array',
            'polydock_store_app_id' => 'integer:nullable',
            'api_token_id' => 'integer',
            'admitted_at' => 'datetime',
            'held_at' => 'datetime',
            'approved_at' => 'datetime',
            'held_reason' => RegistrationHoldReason::class,
        ];
    }
}
