<?php

namespace App\Models;

use App\Enums\PolydockStoreAppStatusEnum;
use App\Polydock\Core\Enums\PolydockAppInstanceStatus;
use App\Traits\HasPolydockVariables;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Database\Factories\PolydockStoreAppFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Str;
use Override;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * @property positive-int $id
 * @property int $polydock_store_id
 * @property string $polydock_app_class
 * @property array|null $app_config
 * @property string $name
 * @property string $description
 * @property string $author
 * @property string|null $website
 * @property string $support_email
 * @property string $lagoon_deploy_git
 * @property string $lagoon_deploy_branch
 * @property string|null $lagoon_post_deploy_script
 * @property string|null $lagoon_pre_upgrade_script
 * @property string|null $lagoon_upgrade_script
 * @property string|null $lagoon_post_upgrade_script
 * @property string|null $lagoon_claim_script
 * @property string|null $lagoon_pre_remove_script
 * @property string|null $lagoon_remove_script
 * @property string|null $email_subject_line
 * @property string|null $email_body_markdown
 * @property PolydockStoreAppStatusEnum $status
 * @property string $uuid
 * @property bool $available_for_trials
 * @property int $target_unallocated_app_instances
 * @property int|null $trial_duration_days
 * @property bool $send_midtrial_email
 * @property string|null $midtrial_email_subject
 * @property string|null $midtrial_email_markdown
 * @property bool $send_one_day_left_email
 * @property string|null $one_day_left_email_subject
 * @property string|null $one_day_left_email_markdown
 * @property bool $send_trial_complete_email
 * @property string|null $trial_complete_email_subject
 * @property string|null $trial_complete_email_markdown
 * @property string|null $lagoon_post_deploy_service
 * @property string|null $lagoon_post_deploy_container
 * @property string|null $lagoon_pre_upgrade_service
 * @property string|null $lagoon_pre_upgrade_container
 * @property string|null $lagoon_upgrade_service
 * @property string|null $lagoon_upgrade_container
 * @property string|null $lagoon_post_upgrade_service
 * @property string|null $lagoon_post_upgrade_container
 * @property string|null $lagoon_claim_service
 * @property string|null $lagoon_claim_container
 * @property string|null $lagoon_pre_remove_service
 * @property string|null $lagoon_pre_remove_container
 * @property string|null $lagoon_remove_service
 * @property string|null $lagoon_remove_container
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property string $lagoon_deploy_region_id_ext
 * @property string $lagoon_deploy_project_prefix
 * @property string $lagoon_deploy_organization_id_ext
 * @property string $lagoon_deploy_private_key
 * @property string|null $lagoon_deploy_organization_key_id
 * @property string|null $amazee_ai_backend_region_id_ext
 * @property int $unallocated_instances_count
 * @property bool $needs_more_unallocated_instances
 * @property string|null $lagoon_deploy_group_name
 * @property int|null $lagoon_auto_idle
 * @property string|null $lagoon_production_environment
 * @property bool $refresh_unallocated_instances
 * @property int $refresh_unallocated_instances_after_days
 * @property int|null $polydock_product_type_id
 * @property bool $redeploy_enabled
 * @property int|null $redeploy_interval_days
 * @property int|null $beta_redeploy_interval_days
 * @property PolydockStore $store
 * @property PolydockProductType|null $productType
 * @property Collection|PolydockAppInstance[] $instances
 * @property Collection|PolydockAppInstance[] $unallocatedInstances
 * @property Collection|PolydockAppInstance[] $allocatedInstances
 * @property Collection|PolydockVariable[] $variables
 * @property string $project_naming_mode
 * @property bool $supports_pre_warming
 * @property string $project_naming_prefix
 * @property array<int, string> $project_naming_adjectives
 * @property array<int, string> $project_naming_nouns
 * @property array{domain_pattern: string, service: string, annotations: array<string, string>}|null $lagoon_custom_route_config
 */
class PolydockStoreApp extends Model
{
    /** @use HasFactory<PolydockStoreAppFactory> */
    use HasFactory;

    use HasPolydockVariables;
    use LogsActivity;

    public const string PROJECT_NAMING_MODE_PATTERN = 'pattern';

    public const string PROJECT_NAMING_MODE_CUSTOM = 'custom';

    protected $fillable = [
        'polydock_store_id',
        'polydock_app_class',
        'app_config',
        'name',
        'description',
        'author',
        'website',
        'support_email',
        'lagoon_deploy_git',
        'lagoon_deploy_branch',
        'lagoon_post_deploy_script',
        'lagoon_pre_upgrade_script',
        'lagoon_upgrade_script',
        'lagoon_post_upgrade_script',
        'lagoon_claim_script',
        'lagoon_pre_remove_script',
        'lagoon_remove_script',
        'email_subject_line',
        'email_body_markdown',
        'mail_theme',
        'status',
        'uuid',
        'available_for_trials',
        'listed_in_marketplace',
        'target_unallocated_app_instances',
        'trial_duration_days',
        'send_midtrial_email',
        'midtrial_email_subject',
        'midtrial_email_markdown',
        'send_one_day_left_email',
        'one_day_left_email_subject',
        'one_day_left_email_markdown',
        'send_trial_complete_email',
        'trial_complete_email_subject',
        'trial_complete_email_markdown',
        'lagoon_post_deploy_service',
        'lagoon_post_deploy_container',
        'lagoon_pre_upgrade_service',
        'lagoon_pre_upgrade_container',
        'lagoon_upgrade_service',
        'lagoon_upgrade_container',
        'lagoon_post_upgrade_service',
        'lagoon_post_upgrade_container',
        'lagoon_claim_service',
        'lagoon_claim_container',
        'lagoon_pre_remove_service',
        'lagoon_pre_remove_container',
        'lagoon_remove_service',
        'lagoon_remove_container',
        'polydock_product_type_id',
        'redeploy_enabled',
        'redeploy_interval_days',
        'beta_redeploy_interval_days',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'lagoon_deploy_private_key',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'name',
                'description',
                'status',
                'polydock_app_class',
                'lagoon_deploy_git',
                'lagoon_deploy_branch',
                'lagoon_post_deploy_script',
                'lagoon_pre_upgrade_script',
                'lagoon_upgrade_script',
                'lagoon_post_upgrade_script',
                'lagoon_claim_script',
                'lagoon_pre_remove_script',
                'lagoon_remove_script',
                'available_for_trials',
                'target_unallocated_app_instances',
                'trial_duration_days',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * The accessors to append to the model's array form.
     *
     * @var list<string>
     */
    protected $appends = [
        'lagoon_deploy_region_id_ext',
        'lagoon_deploy_project_prefix',
        'lagoon_deploy_organization_id_ext',
        'amazee_ai_backend_region_id_ext',
        'unallocated_instances_count',
        'needs_more_unallocated_instances',
        'lagoon_deploy_group_name',
        'lagoon_auto_idle',
        'lagoon_production_environment',
        'refresh_unallocated_instances',
        'refresh_unallocated_instances_after_days',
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
     * @return BelongsTo<PolydockStore, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(PolydockStore::class, 'polydock_store_id');
    }

    /**
     * @return BelongsTo<PolydockProductType, $this>
     */
    public function productType(): BelongsTo
    {
        return $this->belongsTo(PolydockProductType::class, 'polydock_product_type_id');
    }

    /**
     * Get all instances of this store app
     *
     * @return HasMany<PolydockAppInstance, $this>
     */
    public function instances(): HasMany
    {
        return $this->hasMany(PolydockAppInstance::class);
    }

    /**
     * Get the Lagoon deploy region ID attribute
     */
    public function getLagoonDeployRegionIdExtAttribute(): string
    {
        return $this->store->lagoon_deploy_region_id_ext;
    }

    /**
     * Get the Lagoon project prefix attribute.
     *
     * The store prefix (e.g. 'aio-saas-us3') is fixed per store; an optional
     * app-level naming prefix is prepended when set:
     * <app-prefix>-<store-prefix>.
     */
    public function getLagoonDeployProjectPrefixAttribute(): string
    {
        $appPrefix = $this->project_naming_prefix;

        return $appPrefix === ''
            ? $this->store->lagoon_deploy_project_prefix
            : $appPrefix.'-'.$this->store->lagoon_deploy_project_prefix;
    }

    /**
     * Get the Lagoon deploy private key attribute
     */
    public function getLagoonDeployPrivateKeyAttribute(): ?string
    {
        return $this->store->lagoon_deploy_private_key;
    }

    public function getLagoonDeployOrganizationKeyIdAttribute(): ?string
    {
        return $this->store->lagoon_deploy_organization_key_id;
    }

    /**
     * Get the Lagoon deploy organization ID attribute
     */
    public function getLagoonDeployOrganizationIdExtAttribute(): string
    {
        return $this->store->lagoon_deploy_organization_id_ext;
    }

    /**
     * Get the Amazee AI backend region ID attribute
     */
    public function getAmazeeAiBackendRegionIdExtAttribute(): ?string
    {
        return $this->store->amazee_ai_backend_region_id_ext;
    }

    /**
     * Get the number of unallocated instances for this app.
     *
     * Only counts instances that are either claimable (RUNNING_HEALTHY_UNCLAIMED)
     * or actively progressing through the create/deploy pipeline (non-failed, non-terminal).
     * Stuck/failed instances are excluded so they don't block pool refill.
     */
    public function getUnallocatedInstancesCountAttribute(): int
    {
        if (array_key_exists('unallocated_instances_count', $this->attributes)) {
            return (int) $this->attributes['unallocated_instances_count'];
        }

        return $this->instances()
            ->notProtected()
            ->whereNull('user_group_id')
            ->where(function ($query): void {
                $query->where('status', PolydockAppInstanceStatus::RUNNING_HEALTHY_UNCLAIMED)
                    ->orWhereIn('status', PolydockAppInstance::unallocatedInProgressStatuses());
            })
            ->count();
    }

    /**
     * Determine if we need more unallocated instances
     */
    public function getNeedsMoreUnallocatedInstancesAttribute(): bool
    {
        return $this->supports_pre_warming
            && $this->unallocated_instances_count < $this->target_unallocated_app_instances;
    }

    public function getRefreshUnallocatedInstancesAttribute(): bool
    {
        return (bool) data_get($this->app_config, 'refresh_unallocated_instances', false);
    }

    public function getRefreshUnallocatedInstancesAfterDaysAttribute(): int
    {
        return max(1, (int) data_get($this->app_config, 'refresh_unallocated_instances_after_days', 7));
    }

    public function getNeedsUnallocatedMaintenanceAttribute(): bool
    {
        if ($this->needs_more_unallocated_instances) {
            return true;
        }

        if ($this->unallocated_instances_count > $this->target_unallocated_app_instances
            && $this->removableUnallocatedInstancesQuery()->exists()) {
            return true;
        }

        return $this->refresh_unallocated_instances
            && $this->refreshableUnallocatedInstancesQuery()->exists();
    }

    /**
     * Get all unallocated instances of this store app
     *
     * @return HasMany<PolydockAppInstance, $this>
     */
    public function unallocatedInstances(): HasMany
    {
        return $this->instances()->whereNull('user_group_id');
    }

    /**
     * @return HasMany<PolydockAppInstance, $this>
     */
    public function removableUnallocatedInstancesQuery(): HasMany
    {
        return $this->instances()
            ->whereNull('user_group_id')
            ->whereNull('allocation_lock')
            ->notProtected()
            ->where('status', PolydockAppInstanceStatus::RUNNING_HEALTHY_UNCLAIMED)
            ->orderBy('created_at');
    }

    /**
     * @return HasMany<PolydockAppInstance, $this>
     */
    public function refreshableUnallocatedInstancesQuery(): HasMany
    {
        return $this->removableUnallocatedInstancesQuery()
            ->where('created_at', '<=', now()->subDays($this->refresh_unallocated_instances_after_days));
    }

    public function queueUnallocatedInstancesForRemoval(
        int $limit,
        string $statusMessage,
        ?CarbonInterface $olderThan = null,
    ): int {
        if ($limit < 1) {
            return 0;
        }

        $query = $this->removableUnallocatedInstancesQuery();

        if ($olderThan instanceof CarbonInterface) {
            $query->where('created_at', '<=', $olderThan);
        }

        $instances = $query
            ->limit($limit)
            ->get();

        foreach ($instances as $instance) {
            $instance->setStatus(PolydockAppInstanceStatus::PENDING_PRE_REMOVE, $statusMessage);
            $instance->user_group_id = config('polydock.default_user_group_id_for_unallocated_instances', 1);
            $instance->save();
        }

        return $instances->count();
    }

    /**
     * Get all allocated instances of this store app
     *
     * @return HasMany<PolydockAppInstance, $this>
     */
    public function allocatedInstances(): HasMany
    {
        return $this->instances()->whereNotNull('user_group_id');
    }

    /**
     * Get all variables for this store app
     *
     * @return MorphMany<PolydockVariable, $this>
     */
    public function variables(): MorphMany
    {
        return $this->morphMany(PolydockVariable::class, 'variabled');
    }

    /**
     * Get the Lagoon deploy group name attribute
     */
    public function getLagoonDeployGroupNameAttribute(): ?string
    {
        return $this->store->lagoon_deploy_group_name;
    }

    /**
     * Get the Lagoon autoIdle setting from app_config
     */
    public function getLagoonAutoIdleAttribute(): ?int
    {
        return data_get($this->app_config, 'lagoon_auto_idle', 0);
    }

    /**
     * Get the Lagoon production environment from app_config
     */
    public function getLagoonProductionEnvironmentAttribute(): ?string
    {
        return data_get($this->app_config, 'lagoon_production_environment', 'main');
    }

    /**
     * How Lagoon project names are chosen for instances of this app.
     * 'pattern' (default): generated from word lists. 'custom': supplied
     * externally (registration/hook) - pre-warming is not possible.
     */
    public function getProjectNamingModeAttribute(): string
    {
        return data_get($this->app_config, 'project_naming_mode', self::PROJECT_NAMING_MODE_PATTERN);
    }

    public function getSupportsPreWarmingAttribute(): bool
    {
        return $this->project_naming_mode !== self::PROJECT_NAMING_MODE_CUSTOM;
    }

    /**
     * Optional app-level naming prefix, prepended to the store's fixed
     * prefix when generating Lagoon project names.
     */
    public function getProjectNamingPrefixAttribute(): string
    {
        return trim((string) data_get($this->app_config, 'project_naming_prefix', ''), " \t\n\r\0\x0B-");
    }

    /**
     * Optional app-specific adjective word list for pattern naming.
     *
     * @return array<int, string>
     */
    public function getProjectNamingAdjectivesAttribute(): array
    {
        return $this->cleanWordList(data_get($this->app_config, 'project_naming_adjectives', []));
    }

    /**
     * Optional app-specific noun word list for pattern naming.
     *
     * @return array<int, string>
     */
    public function getProjectNamingNounsAttribute(): array
    {
        return $this->cleanWordList(data_get($this->app_config, 'project_naming_nouns', []));
    }

    /**
     * Custom Lagoon route (LAGOON_ROUTES_JSON) config from app_config.
     * Returns null when disabled or incomplete.
     *
     * @return array{domain_pattern: string, service: string, annotations: array<string, string>}|null
     */
    public function getLagoonCustomRouteConfigAttribute(): ?array
    {
        if (! data_get($this->app_config, 'lagoon_custom_route_enabled', false)) {
            return null;
        }

        $domainPattern = trim((string) data_get($this->app_config, 'lagoon_custom_route_domain_pattern', ''));
        $service = trim((string) data_get($this->app_config, 'lagoon_custom_route_service', ''));

        if ($domainPattern === '' || $service === '') {
            return null;
        }

        $annotations = [];
        foreach ((array) data_get($this->app_config, 'lagoon_custom_route_annotations', []) as $key => $value) {
            $key = trim((string) $key);
            $value = trim((string) $value);
            if ($key !== '' && $value !== '') {
                $annotations[$key] = $value;
            }
        }

        return [
            'domain_pattern' => $domainPattern,
            'service' => $service,
            'annotations' => $annotations,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function cleanWordList(mixed $words): array
    {
        $clean = [];
        foreach ((array) $words as $word) {
            $word = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9-]+/', '-', (string) $word), '-'));
            if ($word !== '') {
                $clean[] = $word;
            }
        }

        return $clean;
    }

    /**
     * Resolve the redeploy cadence (in days) that applies to an instance of this
     * app, given whether that instance belongs to a beta group. Beta groups use
     * the beta interval when one is set, otherwise they fall back to the default.
     *
     * Returns null when no applicable interval is configured (do not auto-redeploy).
     */
    public function effectiveRedeployIntervalDays(bool $isBeta = false): ?int
    {
        if ($isBeta && $this->beta_redeploy_interval_days !== null) {
            return $this->beta_redeploy_interval_days;
        }

        return $this->redeploy_interval_days;
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'status' => PolydockStoreAppStatusEnum::class,
            'app_config' => 'array',
            'available_for_trials' => 'boolean',
            'listed_in_marketplace' => 'boolean',
            'target_unallocated_app_instances' => 'integer',
            'send_midtrial_email' => 'boolean',
            'send_one_day_left_email' => 'boolean',
            'send_trial_complete_email' => 'boolean',
            'redeploy_enabled' => 'boolean',
            'redeploy_interval_days' => 'integer',
            'beta_redeploy_interval_days' => 'integer',
        ];
    }
}
