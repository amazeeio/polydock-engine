<?php

namespace App\Filament\Admin\Resources\PolydockAppInstanceResource\Pages;

use App\Enums\PolydockStoreAppStatusEnum;
use App\Filament\Admin\Resources\PolydockAppInstanceResource;
use App\Models\PolydockStoreApp;
use App\Models\UserRemoteRegistration;
use App\Polydock\Core\Attributes\PolydockAppInstanceFields;
use App\Services\PolydockAppClassDiscovery;
use BackedEnum;
use Exception;
use Filament\Actions\Action;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Log;

class CreatePolydockAppInstance extends Page
{
    protected static string $resource = PolydockAppInstanceResource::class;

    protected string $view = 'filament.admin.pages.create-polydock-app-instance';

    protected static ?string $title = 'Create App Instance';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-plus-circle';

    /**
     * @var array<string, mixed>
     */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill([
            'aup_and_privacy_acceptance' => true,
            'opt_in_to_product_updates' => true,
            'is_trial' => true,
            'custom_fields' => [],
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('User Information')
                    ->description('Enter the user details for the instance owner')
                    ->schema([
                        TextInput::make('email')
                            ->email()
                            ->required()
                            ->maxLength(255)
                            ->placeholder('user@example.com')
                            ->columnSpan(2),
                        TextInput::make('first_name')
                            ->required()
                            ->maxLength(255)
                            ->placeholder('John'),
                        TextInput::make('last_name')
                            ->required()
                            ->maxLength(255)
                            ->placeholder('Doe'),
                        TextInput::make('organization')
                            ->maxLength(255)
                            ->placeholder('Acme Inc.'),
                        TextInput::make('job_title')
                            ->maxLength(255)
                            ->placeholder('Developer'),
                    ])
                    ->columns(2),

                Section::make('App Configuration')
                    ->description('Select the app and configure instance settings')
                    ->schema([
                        Select::make('trial_app')
                            ->label('Store App')
                            ->options(
                                PolydockStoreApp::query()
                                    ->where('available_for_trials', true)
                                    ->where('status', PolydockStoreAppStatusEnum::AVAILABLE)
                                    ->get()
                                    ->mapWithKeys(fn ($app): array => [$app->uuid => $app->name.' ('.$app->store->name.')']),
                            )
                            ->required()
                            ->searchable()
                            ->live()
                            ->placeholder('Select an app'),
                        Toggle::make('is_trial')
                            ->label('Is Trial Instance')
                            ->default(true)
                            ->helperText(
                                'If enabled, trial duration and emails will be configured based on the store app settings',
                            ),
                    ]),

                Section::make('Consent & Preferences')
                    ->description('These are auto-accepted for admin-created instances')
                    ->schema([
                        Toggle::make('aup_and_privacy_acceptance')
                            ->label('AUP and Privacy Acceptance')
                            ->default(true)
                            ->disabled()
                            ->dehydrated(),
                        Toggle::make('opt_in_to_product_updates')
                            ->label('Opt-in to Product Updates')
                            ->default(true),
                    ])
                    ->columns(2),

                Section::make('Instance Configuration')
                    ->description('Configure instance-specific settings defined by the app class.')
                    ->schema(function (Get $get): array {
                        $storeAppUuid = $get('trial_app');
                        if (empty($storeAppUuid)) {
                            return [];
                        }

                        $storeApp = PolydockStoreApp::where('uuid', $storeAppUuid)->first();
                        if (! $storeApp || empty($storeApp->polydock_app_class)) {
                            return [];
                        }

                        return app(PolydockAppClassDiscovery::class)
                            ->getAppInstanceFormSchema($storeApp->polydock_app_class);
                    })
                    ->visible(function (Get $get): bool {
                        $storeAppUuid = $get('trial_app');
                        if (empty($storeAppUuid)) {
                            return false;
                        }

                        $storeApp = PolydockStoreApp::where('uuid', $storeAppUuid)->first();
                        if (! $storeApp || empty($storeApp->polydock_app_class)) {
                            return false;
                        }

                        return ! empty(app(PolydockAppClassDiscovery::class)
                            ->getAppInstanceFormSchema($storeApp->polydock_app_class));
                    })
                    ->collapsible()
                    ->columnSpanFull(),

                Grid::make(2)->schema([
                    Section::make('Custom Fields')
                        ->description(
                            'Add additional key-value data to pass through to the Polydock webhooks (e.g. to be consumed by n8n)',
                        )
                        ->schema([
                            KeyValue::make('custom_fields')
                                ->label('')
                                ->keyLabel('Field Name')
                                ->valueLabel('Value')
                                ->addActionLabel('Add Custom Field')
                                ->reorderable()
                                ->columnSpanFull(),
                        ])
                        ->columnSpan(1),
                ]),
            ])
            ->statePath('data');
    }

    public function create(): void
    {
        $data = $this->form->getState();

        $safeLogData = [
            'email' => $data['email'] ?? null,
            'trial_app' => $data['trial_app'] ?? null,
            'is_trial' => $data['is_trial'] ?? null,
        ];

        Log::info('Admin creating app instance', $safeLogData);
        try {
            // Build the request data array
            $requestData = [
                'email' => $data['email'],
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'organization' => $data['organization'] ?? '',
                'job_title' => $data['job_title'] ?? '',
                'register_type' => 'REQUEST_TRIAL',
                'trial_app' => $data['trial_app'],
                'aup_and_privacy_acceptance' => filter_var($data['aup_and_privacy_acceptance'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
                'opt_in_to_product_updates' => filter_var($data['opt_in_to_product_updates'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
                'admin_created' => true,
                'is_trial' => $data['is_trial'],
            ];

            // Merge custom fields into request data
            if (! empty($data['custom_fields'])) {
                $requestData = array_merge($requestData, $data['custom_fields']);
            }

            // Extract and merge instance config fields (prefixed with 'instance_config_')
            $instanceConfigPrefix = PolydockAppInstanceFields::FIELD_PREFIX;
            foreach ($data as $key => $value) {
                if (str_starts_with((string) $key, $instanceConfigPrefix) && $value !== null && $value !== '') {
                    $requestData[$key] = $value;
                }
            }

            // Create the UserRemoteRegistration record
            $registration = UserRemoteRegistration::create([
                'email' => $data['email'],
                'request_data' => $requestData,
                'source' => 'admin panel',
                // Created by an admin on purpose: never held by the signup caps.
                'approved_at' => now(),
            ]);

            Log::info('Created registration for admin-initiated instance', [
                'registration_id' => $registration->id,
                'registration_uuid' => $registration->uuid,
            ]);

            Notification::make()
                ->title('Instance creation started')
                ->body('The app instance is being created. You can track its progress in the App Instances list.')
                ->success()
                ->send();

            // Redirect to the registrations list so they can track progress
            $this->redirect(PolydockAppInstanceResource::getUrl('index'));
        } catch (Exception $e) {
            Log::error('Failed to create admin-initiated instance', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            Notification::make()
                ->title('Failed to create instance')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    /**
     * @return array<int, Action>
     */
    protected function getFormActions(): array
    {
        return [
            Action::make('create')
                ->label('Create Instance')
                ->submit('create'),
        ];
    }
}
