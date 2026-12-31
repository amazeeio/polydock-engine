<?php

namespace App\Models;

use App\Enums\UserGroupRoleEnum;
use App\Polydock\Core\Enums\PolydockAppInstanceStatus;
use Database\Factories\UserGroupFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class UserGroup extends Model
{
    /** @use HasFactory<UserGroupFactory> */
    use HasFactory;

    use LogsActivity;

    protected $fillable = [
        'name',
        'slug',
        'is_beta',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'slug'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * Get the users associated with the group.
     *
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_user_group')
            ->withPivot('role')
            ->withTimestamps();
    }

    /**
     * Get the users who are owners of the group.
     *
     * @return BelongsToMany<User, $this>
     */
    public function owners(): BelongsToMany
    {
        return $this->users()->wherePivot('role', UserGroupRoleEnum::OWNER->value);
    }

    /**
     * Get the users who are members of the group.
     *
     * @return BelongsToMany<User, $this>
     */
    public function members(): BelongsToMany
    {
        return $this->users()->wherePivot('role', UserGroupRoleEnum::MEMBER->value);
    }

    /**
     * Get the users who are admins of the group.
     *
     * @return BelongsToMany<User, $this>
     */
    public function admins(): BelongsToMany
    {
        return $this->users()->wherePivot('role', UserGroupRoleEnum::ADMIN->value);
    }

    /**
     * Get the users who are viewers of the group.
     *
     * @return BelongsToMany<User, $this>
     */
    public function viewers(): BelongsToMany
    {
        return $this->users()->wherePivot('role', UserGroupRoleEnum::VIEWER->value);
    }

    /**
     * Get the app instances associated with the group.
     *
     * @return HasMany<PolydockAppInstance, $this>
     */
    public function appInstances(): HasMany
    {
        return $this->hasMany(PolydockAppInstance::class);
    }

    /**
     * @return HasMany<PolydockAppInstance, $this>
     */
    public function appInstancesStageCreate(): HasMany
    {
        return $this->appInstances()->whereIn('status', PolydockAppInstance::$stageCreateStatuses);
    }

    /**
     * @return HasMany<PolydockAppInstance, $this>
     */
    public function appInstancesStageDeploy(): HasMany
    {
        return $this->appInstances()->whereIn('status', PolydockAppInstance::$stageDeployStatuses);
    }

    /**
     * @return HasMany<PolydockAppInstance, $this>
     */
    public function appInstancesStageUpgrade(): HasMany
    {
        return $this->appInstances()->whereIn('status', PolydockAppInstance::$stageUpgradeStatuses);
    }

    /**
     * @return HasMany<PolydockAppInstance, $this>
     */
    public function appInstancesStageRemove(): HasMany
    {
        return $this->appInstances()->whereIn('status', PolydockAppInstance::$stageRemoveStatuses);
    }

    /**
     * @return HasMany<PolydockAppInstance, $this>
     */
    public function appInstancesStageRunning(): HasMany
    {
        return $this->appInstances()->whereIn('status', PolydockAppInstance::$stageRunningStatuses);
    }

    /**
     * @return HasMany<PolydockAppInstance, $this>
     */
    public function appInstancesFailed(): HasMany
    {
        return $this->appInstances()->whereIn('status', PolydockAppInstance::$failedStatuses);
    }

    public function hasProtectedInstances(): bool
    {
        return PolydockAppInstance::withTrashed()->where('user_group_id', $this->id)->where('is_protected', true)->exists();
    }

    /**
     * Get the group name.
     */
    public function getName(): string
    {
        return $this->name;
    }

    #[\Override]
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($userGroup): void {
            if (empty($userGroup->slug)) {
                $slug = Str::slug($userGroup->name);
                $originalSlug = $slug;
                $count = 1;

                while (static::where('slug', $slug)->exists()) {
                    $slug = $originalSlug.'-'.$count;
                    $count++;
                }

                $userGroup->slug = $slug;
            }
        });

        // Deleting the group would clear the owner of its instances.
        static::deleting(function (self $userGroup): void {
            if ($userGroup->hasProtectedInstances()) {
                throw new ConflictHttpException("Group {$userGroup->id} has protected app instances and cannot be deleted.");
            }
        });
    }

    public function getNewAppInstanceForThisApp(
        PolydockStoreApp $storeApp,
        ?string $name = null,
        ?string $allocationKey = null,
    ): PolydockAppInstance {
        return self::getNewAppInstanceForThisAppForThisGroup($storeApp, $this, $name, $allocationKey);
    }

    /**
     * Pass an allocation key to make this safe to retry: a second call with the
     * same key returns the instance the first call allocated. Calls with the
     * same key must not run in parallel.
     */
    public static function getNewAppInstanceForThisAppForThisGroup(
        PolydockStoreApp $storeApp,
        UserGroup $userGroup,
        ?string $name = null,
        ?string $allocationKey = null,
    ): PolydockAppInstance {
        Log::info('Creating unallocated instance', [
            'app_id' => $storeApp->id,
            'app_name' => $storeApp->name,
            'requested_name' => $name,
        ]);

        $allocationLock = $allocationKey ?? Str::uuid()->toString();
        $lockedInstance = null;

        if ($allocationKey !== null) {
            $lockedInstance = PolydockAppInstance::where('allocation_lock', $allocationKey)->first();

            // Past these two statuses it is already being processed. In them, the
            // interrupted call may not have queued the next step.
            if ($lockedInstance?->status === PolydockAppInstanceStatus::NEW) {
                $lockedInstance->setStatus(PolydockAppInstanceStatus::PENDING_PRE_CREATE)->save();
            }

            if ($lockedInstance !== null && $lockedInstance->status !== PolydockAppInstanceStatus::RUNNING_HEALTHY_UNCLAIMED) {
                return $lockedInstance;
            }
        }

        // If no custom name is requested, attempt to grab an unallocated instance
        if ($name === null && $lockedInstance === null) {
            // Attempt to lock a single unallocated instance for this store app
            PolydockAppInstance::where('polydock_store_app_id', $storeApp->id)
                ->whereNull('user_group_id')
                ->whereNull('allocation_lock')
                ->notProtected()
                ->where('status', PolydockAppInstanceStatus::RUNNING_HEALTHY_UNCLAIMED)
                ->limit(1)
                ->update(['allocation_lock' => $allocationLock, 'user_group_id' => $userGroup->id]);

            // Check if we got a lock by querying for the instance with our lock
            $lockedInstance = PolydockAppInstance::where('polydock_store_app_id', $storeApp->id)
                ->where('allocation_lock', $allocationLock)
                ->first();
        }

        if ($lockedInstance) {
            Log::info('Grabbed unallocated instance via lock', [
                'app_id' => $storeApp->id,
                'app_name' => $storeApp->name,
                'group_id' => $userGroup->id,
                'group_name' => $userGroup->name,
                'app_instance_id' => $lockedInstance->id,
                'allocation_lock' => $allocationLock,
            ]);

            if ($lockedInstance->remoteRegistration) {
                $lockedInstance->remoteRegistration->setResultValue('message', 'Configuring trial authentication...');
                if ($lockedInstance->getKeyValue('lagoon-generate-app-admin-username')) {
                    $lockedInstance->remoteRegistration->setResultValue(
                        'app_admin_username',
                        $lockedInstance->getKeyValue('lagoon-generate-app-admin-username'),
                    );
                }

                if ($lockedInstance->getKeyValue('lagoon-generate-app-admin-password')) {
                    $lockedInstance->remoteRegistration->setResultValue(
                        'app_admin_password',
                        $lockedInstance->getKeyValue('lagoon-generate-app-admin-password'),
                    );
                }
                $lockedInstance->remoteRegistration->save();
            }

            $lockedInstance
                ->setStatus(PolydockAppInstanceStatus::PENDING_POLYDOCK_CLAIM)
                ->save();

            return $lockedInstance;
        }
        $appInstance = new PolydockAppInstance([
            'name' => $name,
            'polydock_store_app_id' => $storeApp->id,
            'user_group_id' => $userGroup->id,
            'status' => PolydockAppInstanceStatus::PENDING_PRE_CREATE,
            'config' => [], // Empty config for now
        ]);
        // Not mass assignable, so it has to be set on its own.
        $appInstance->allocation_lock = $allocationLock;
        $appInstance->save();
        Log::info('Allocated app instance created for group', [
            'app_id' => $storeApp->id,
            'app_name' => $storeApp->name,
            'group_id' => $userGroup->id,
            'group_name' => $userGroup->name,
        ]);

        return $appInstance;
    }

    #[\Override]
    protected function casts(): array
    {
        return [
            'is_beta' => 'boolean',
        ];
    }
}
