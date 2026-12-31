<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\ApiTokenResource\Pages\ListApiTokens;
use App\Models\User;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use UnitEnum;

class ApiTokenResource extends Resource
{
    protected static ?string $model = PersonalAccessToken::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-key';

    protected static string|UnitEnum|null $navigationGroup = 'Users';

    protected static ?string $navigationLabel = 'API Tokens';

    protected static ?int $navigationSort = 120;

    #[\Override]
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('tokenable_type', User::class);
    }

    #[\Override]
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('tokenable.email')
                    ->label('Owner')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('abilities')
                    ->formatStateUsing(
                        static fn (mixed $state): string => is_array($state) ? implode(', ', $state) : (string) $state
                    )
                    ->label('Abilities')
                    ->wrap(),
                TextColumn::make('last_used_at')
                    ->dateTime()
                    ->sortable()
                    ->placeholder('Never'),
                TextColumn::make('expires_at')
                    ->dateTime()
                    ->sortable()
                    ->placeholder('Never'),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->recordActions([
                Action::make('registrationCaps')
                    ->label('Signup caps')
                    ->icon('heroicon-o-adjustments-horizontal')
                    ->fillForm(fn (PersonalAccessToken $record): array => $record->only(['daily_registration_cap', 'weekly_registration_cap']))
                    ->schema(self::registrationCapFields())
                    ->action(function (PersonalAccessToken $record, array $data): void {
                        $caps = [
                            'daily_registration_cap' => $data['daily_registration_cap'] ?? null,
                            'weekly_registration_cap' => $data['weekly_registration_cap'] ?? null,
                        ];
                        $record->forceFill($caps)->save();

                        activity('audit')
                            ->performedOn($record)
                            ->causedBy(Auth::user())
                            ->withProperties(['action' => 'filament.update_token_caps', ...$caps])
                            ->log('API token signup caps changed (admin UI)');
                    }),
                DeleteAction::make()
                    ->label('Revoke'),
            ])
            ->toolbarActions([]);
    }

    /**
     * @return list<TextInput>
     */
    public static function registrationCapFields(): array
    {
        return [
            TextInput::make('daily_registration_cap')
                ->label('Signups per 24 hours')
                ->helperText('Only for registrations.create. Empty: only the system-wide cap applies.')
                ->integer()
                ->minValue(1),
            TextInput::make('weekly_registration_cap')
                ->label('Signups per 7 days')
                ->integer()
                ->minValue(1),
        ];
    }

    #[\Override]
    public static function canCreate(): bool
    {
        return false;
    }

    #[\Override]
    public static function getPages(): array
    {
        return [
            'index' => ListApiTokens::route('/'),
        ];
    }
}
