<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\ApiTokenResource\Pages;

use App\Filament\Admin\Resources\ApiTokenResource;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

class ListApiTokens extends ListRecords
{
    protected static string $resource = ApiTokenResource::class;

    #[\Override]
    protected function getHeaderActions(): array
    {
        return [
            Action::make('createToken')
                ->label('Create Token')
                ->icon('heroicon-o-plus')
                ->modalHeading('Create API token')
                ->modalDescription('The token will only be shown once after creation.')
                ->schema([
                    Select::make('user_id')
                        ->label('Owner user')
                        ->required()
                        ->searchable()
                        ->getSearchResultsUsing(
                            fn (string $search): array => User::query()
                                ->where('email', 'like', "%{$search}%")
                                ->orderBy('email')
                                ->limit(50)
                                ->pluck('email', 'id')
                                ->all(),
                        )
                        ->getOptionLabelUsing(
                            fn ($value): ?string => User::query()
                                ->whereKey($value)
                                ->value('email'),
                        ),
                    TextInput::make('token_name')
                        ->label('Token name')
                        ->required()
                        ->maxLength(255),
                    CheckboxList::make('abilities')
                        ->label('Abilities')
                        ->options([
                            'instances.read' => 'instances.read',
                            'instances.write' => 'instances.write',
                            'registrations.create' => 'registrations.create (partner signups)',
                            '*' => '* (full access)',
                        ])
                        ->default(['instances.read'])
                        ->required()
                        ->minItems(1)
                        ->columns(1),
                    DateTimePicker::make('expires_at')
                        ->label('Expires at')
                        ->seconds(false),
                    ...ApiTokenResource::registrationCapFields(),
                ])
                ->action(function (array $data): void {
                    /** @var User $user */
                    $user = User::query()->findOrFail($data['user_id']);
                    $abilities = array_values(Arr::wrap($data['abilities']));
                    $expiresAt = empty($data['expires_at']) ? null : Carbon::parse((string) $data['expires_at']);
                    $token = $user->createToken(
                        name: (string) $data['token_name'],
                        abilities: $abilities,
                        expiresAt: $expiresAt,
                    );

                    $token->accessToken->forceFill([
                        'daily_registration_cap' => $data['daily_registration_cap'] ?? null,
                        'weekly_registration_cap' => $data['weekly_registration_cap'] ?? null,
                    ])->save();

                    activity('audit')
                        ->performedOn($user)
                        ->causedBy(auth()->user())
                        ->withProperties([
                            'action' => 'filament.create_token',
                            'owner_email' => $user->email,
                            'abilities' => $abilities,
                            'expires_at' => $expiresAt?->toDateTimeString(),
                        ])
                        ->log('API token created (admin UI)');

                    Notification::make()
                        ->title('API token created')
                        ->body("Copy this token now. It will not be shown again:\n{$token->plainTextToken}")
                        ->success()
                        ->persistent()
                        ->send();
                }),
        ];
    }
}
