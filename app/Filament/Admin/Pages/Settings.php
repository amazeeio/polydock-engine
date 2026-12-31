<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Resources\UserRemoteRegistrationResource;
use App\Models\RegistrationLimits;
use App\Models\UserRemoteRegistration;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * The system-wide signup limits, which can be changed here, and a read-only
 * overview of the settings that come from environment variables.
 *
 * @property-read Schema $form
 */
class Settings extends Page
{
    private const array LIMITS = ['daily_cap', 'weekly_cap', 'lookalike_days', 'api_instance_daily_cap', 'signups_paused'];

    /**
     * Section => variable => [label, config key, optional note]. Never add a
     * secret here: list it in SECRETS, which only shows whether it is set.
     */
    private const array ENVIRONMENT = [
        'Signups' => [
            'POLYDOCK_REGISTER_REQUIRE_TOKEN' => ['API signups need a token', 'polydock.registration.require_token'],
            'RECAPTCHA_ENABLED' => ['reCAPTCHA on hosted forms', 'services.recaptcha.enabled', 'Always off on Lagoon environments that are not production.'],
            'POLYDOCK_REGISTER_ONLY_CAPTURES' => ['Only record signups, create no trials', 'polydock.register_only_captures'],
            'POLYDOCK_REGISTER_SIMULATE_ROUND_ROBIN' => ['Test mode: simulated results', 'polydock.register_simulate_round_robin'],
            'POLYDOCK_REGISTER_SIMULATE_ERROR' => ['Test mode: simulated errors', 'polydock.register_simulate_error'],
        ],
        'Purging and cleanup' => [
            'POLYDOCK_PURGE_MAX_PER_RUN' => ['Projects purged per run', 'polydock.cleanup.purge_max_per_run', 'Runs every 10 minutes. 0 turns purging off.'],
            'POLYDOCK_PROJECT_GRACE_DAYS' => ['Days between removal and purge', 'polydock.cleanup.project_grace_period_days'],
            'POLYDOCK_PURGE_POLL_INTERVAL' => ['Minutes between purge attempts', 'polydock.cleanup.purge_poll_interval_minutes'],
            'POLYDOCK_PURGE_MAX_POLLS' => ['Purge attempts before giving up', 'polydock.cleanup.purge_max_poll_attempts'],
            'POLYDOCK_FAILED_SWEEP_MAX_PER_RUN' => ['Failed instances removed per run', 'polydock.cleanup.failed_sweep_max_per_run', 'Runs every hour. 0 turns the removal off.'],
            'POLYDOCK_FAILED_RETENTION_DAYS' => ['Days to keep failed instances', 'polydock.cleanup.failed_instance_retention_days'],
            'POLYDOCK_INSTANCE_LOG_RETENTION_DAYS' => ['Days to keep instance logs', 'polydock.cleanup.instance_log_retention_days'],
        ],
        'Trials' => [
            'POLYDOCK_MAX_PER_RUN_DISPATCH_MIDTRIAL_EMAILS' => ['Mid-trial emails per run', 'polydock.max_per_run_dispatch_midtrial_emails'],
            'POLYDOCK_MAX_PER_RUN_DISPATCH_ONE_DAY_LEFT_EMAILS' => ['One-day-left emails per run', 'polydock.max_per_run_dispatch_one_day_left_emails'],
            'POLYDOCK_MAX_PER_RUN_DISPATCH_TRIAL_COMPLETE_EMAILS' => ['Trial-complete emails per run', 'polydock.max_per_run_dispatch_trial_complete_emails'],
            'POLYDOCK_MAX_PER_RUN_DISPATCH_TRIAL_COMPLETE_STAGE_REMOVAL' => ['Ended trials removed per run', 'polydock.max_per_run_dispatch_trial_complete_stage_removal'],
        ],
        'Deployments' => [
            'POLYDOCK_DEPLOY_MAX_PER_RUN' => ['Scheduled redeploys per run', 'polydock.deploy.max_per_run'],
            'POLYDOCK_PREWARM_BATCH' => ['Pre-warmed instances per batch', 'polydock.deploy.prewarm_batch'],
            'POLYDOCK_DEPLOY_JITTER_MINUTES' => ['Minutes to spread redeploys over', 'polydock.deploy.schedule_jitter_minutes'],
            'POLYDOCK_DEPLOY_POLL_INTERVAL' => ['Minutes between status checks', 'polydock.deploy.poll_interval_minutes'],
            'POLYDOCK_DEPLOY_MAX_POLLS' => ['Status checks before giving up', 'polydock.deploy.max_poll_attempts'],
        ],
        'Connections' => [
            'FTLAGOON_ENDPOINT' => ['Lagoon API', 'polydock.service_providers_singletons.PolydockServiceProviderFTLagoon.endpoint'],
            'AMAZEE_AI_BACKEND_BASE_URL' => ['amazee.ai backend', 'polydock.service_providers_singletons.PolydockServiceProviderAmazeeAiBackend.base_url'],
            'MAIL_MAILER' => ['Mail service', 'mail.default'],
            'MAIL_FROM_ADDRESS' => ['Emails are sent from', 'mail.from.address'],
            'POLYDOCK_REDIRECT_LANDING_PAGE_TO' => ['Home page redirects to', 'polydock.redirect_landing_page_to'],
        ],
    ];

    private const array SECRETS = [
        'SLACK_ALERT_WEBHOOK' => ['Slack alerts', 'slack-alerts.webhook_urls.default'],
        'POLYDOCK_HEALTH_TOKEN' => ['Instance health callback token', 'polydock.health_token'],
    ];

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?string $title = 'Settings';

    protected static ?string $slug = 'settings';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    #[\Override]
    public static function canAccess(): bool
    {
        return Auth::user()?->hasRole('super_admin') ?? false;
    }

    public function mount(): void
    {
        $this->form->fill(RegistrationLimits::current()->only(self::LIMITS));
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Pause signups')
                    ->schema([
                        Toggle::make('signups_paused')
                            ->label('Hold all new signups')
                            ->helperText('Applies to hosted forms and integrations. People are told their trial will take longer. When you turn this off, held signups are created within an hour, up to the caps. You can still approve one yourself.'),
                    ]),
                Section::make('Signup caps')
                    ->description('The most trials that signups can create, across all hosted forms and integrations. Signups over a cap are held and created later. To limit one integration, use Signup caps on its API token.')
                    ->columns(2)
                    ->schema([
                        $this->limitField('daily_cap', 'Per 24 hours')
                            ->helperText(fn (): string => '0 is unlimited. Created in the last 24 hours: '.$this->admittedSince(now()->subDay())),
                        $this->limitField('weekly_cap', 'Per 7 days')
                            ->helperText(fn (): string => '0 is unlimited. Created in the last 7 days: '.$this->admittedSince(now()->subWeek())),
                    ]),
                Section::make('Repeat signups')
                    ->description('Holds a signup for review if a recent one had the same name, or nearly the same email address.')
                    ->schema([
                        $this->limitField('lookalike_days', 'Days to look back')
                            ->maxValue(365)
                            ->helperText('0 turns the check off.'),
                    ]),
                Section::make('Instances created through the API')
                    ->description('For POST /api/instance, which the signup caps and the pause do not cover. Requests over the cap are refused, not held.')
                    ->schema([
                        $this->limitField('api_instance_daily_cap', 'Per API token, per 24 hours')
                            ->helperText('0 is unlimited.'),
                    ]),
            ]);
    }

    #[\Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([Action::make('save')->label('Save signup limits')->submit('save')]),
                ]),
            Section::make('Set by environment variables')
                ->description('Read-only. To change one of these, set the variable on the Lagoon environment, then redeploy.')
                ->schema([
                    ...array_map($this->environmentSection(...), array_keys(self::ENVIRONMENT), self::ENVIRONMENT),
                    $this->environmentSection('Secrets', self::SECRETS, isSecret: true),
                ]),
        ]);
    }

    /**
     * @param  array<string, array{0: string, 1: string, 2?: string}>  $settings
     */
    private function environmentSection(string $heading, array $settings, bool $isSecret = false): Section
    {
        $entries = [];

        foreach ($settings as $variable => $setting) {
            $value = config($setting[1]);
            $entries[] = TextEntry::make($variable)
                ->label($setting[0])
                ->state(match (true) {
                    blank($value) => 'Not set',
                    $isSecret => 'Set',
                    is_bool($value) => $value ? 'On' : 'Off',
                    is_scalar($value) => (string) $value,
                    default => 'Not set',
                })
                ->helperText(isset($setting[2]) ? "{$variable}. {$setting[2]}" : $variable);
        }

        return Section::make($heading)->compact()->columns(['xl' => 2])->schema($entries);
    }

    public function save(): void
    {
        $state = $this->form->getState();

        // Safe when two admins make the first save at the same time.
        $limits = RegistrationLimits::query()->firstOrCreate(['id' => 1]);
        $old = $limits->only(self::LIMITS);
        $limits->fill($state)->save();

        activity('audit')
            ->performedOn($limits)
            ->causedBy(Auth::user())
            ->withProperties([
                'action' => 'filament.update_signup_limits',
                'old' => $old,
                'new' => $limits->only(self::LIMITS),
            ])
            ->log('System-wide signup limits changed (admin UI)');

        Notification::make()
            ->title('Signup limits saved')
            ->body('They apply to new signups now. Held signups that fit are released within an hour.')
            ->success()
            ->send();
    }

    /**
     * @return array<Action>
     */
    #[\Override]
    protected function getHeaderActions(): array
    {
        return [
            Action::make('held')
                ->label(fn (): string => 'Held signups: '.UserRemoteRegistration::query()->held()->count())
                ->color('gray')
                ->url(UserRemoteRegistrationResource::getUrl('index', ['filters' => ['held' => ['isActive' => true]]])),
        ];
    }

    /**
     * @param  'daily_cap'|'weekly_cap'|'lookalike_days'|'api_instance_daily_cap'  $name
     */
    private function limitField(string $name, string $label): TextInput
    {
        $default = RegistrationLimits::default($name);
        $variable = 'POLYDOCK_REGISTRATION_'.strtoupper($name);

        return TextInput::make($name)
            ->label($label)
            ->placeholder((string) (is_scalar($default) ? $default : 0))
            ->hint('If empty: '.(is_scalar($default) ? $default : 0).", from {$variable}")
            ->integer()
            ->minValue(0)
            ->maxValue(100000);
    }

    private function admittedSince(Carbon $since): int
    {
        return UserRemoteRegistration::query()->where('admitted_at', '>=', $since)->count();
    }
}
