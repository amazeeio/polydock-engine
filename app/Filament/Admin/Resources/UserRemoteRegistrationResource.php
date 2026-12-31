<?php

namespace App\Filament\Admin\Resources;

use App\Enums\RegistrationHoldReason;
use App\Enums\UserRemoteRegistrationStatusEnum;
use App\Enums\UserRemoteRegistrationType;
use App\Filament\Admin\Resources\UserRemoteRegistrationResource\Pages\ListUserRemoteRegistrations;
use App\Filament\Admin\Resources\UserRemoteRegistrationResource\Pages\ViewUserRemoteRegistration;
use App\Models\PolydockStore;
use App\Models\PolydockStoreApp;
use App\Models\UserRemoteRegistration;
use App\Services\RegistrationGate;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class UserRemoteRegistrationResource extends Resource
{
    protected static ?string $model = UserRemoteRegistration::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-user-plus';

    protected static string|UnitEnum|null $navigationGroup = 'Users';

    protected static ?string $navigationLabel = 'Remote Registrations';

    protected static ?int $navigationSort = 3;

    #[\Override]
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                //
            ]);
    }

    #[\Override]
    public static function table(Table $table): Table
    {
        return $table
            ->searchable()
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('type')
                    ->badge()
                    ->color(fn ($state): ?string => $state instanceof UserRemoteRegistrationType ? $state->getColor() : 'gray')
                    ->icon(fn ($state): ?string => $state instanceof UserRemoteRegistrationType ? $state->getIcon() : '')
                    ->sortable(),
                TextColumn::make('email')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('user.name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('userGroup.name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('storeApp.store.name')
                    ->label('Store')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('storeApp.name')
                    ->label('Store App')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(fn ($state): string => match ($state->value) {
                        'pending' => 'warning',
                        'processing' => 'info',
                        'success' => 'success',
                        'failed' => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),
                TextColumn::make('held_reason')
                    ->label('Held')
                    ->badge()
                    ->color('warning')
                    ->state(fn (UserRemoteRegistration $record): ?RegistrationHoldReason => $record->isHeld() ? $record->held_reason : null),
                TextColumn::make('source')
                    ->placeholder('Unknown')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('created_at')->dateTime()
                    ->sortable(),
            ])
            ->filters([
                Filter::make('held')
                    ->label('Held for review')
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('held_at')->where('status', UserRemoteRegistrationStatusEnum::PENDING)),
                SelectFilter::make('store_id')
                    ->label('Store')
                    ->options(fn () => PolydockStore::pluck('name', 'id'))
                    ->query(fn ($query, array $data) => $query->when($data['value'], fn ($query) => $query->whereHas('storeApp', fn ($q) => $q->where('polydock_store_id', $data['value'])))),
                SelectFilter::make('store_app_id')
                    ->label('Store App')
                    ->options(fn () => PolydockStoreApp::pluck('name', 'id'))
                    ->query(fn ($query, array $data) => $query->when($data['value'], fn ($query) => $query->where('polydock_store_app_id', $data['value']))),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('approve')
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->visible(fn (UserRemoteRegistration $record): bool => $record->isHeld())
                    ->requiresConfirmation()
                    ->modalDescription('This creates the trial now, even if a cap is reached.')
                    ->action(function (UserRemoteRegistration $record): void {
                        app(RegistrationGate::class)->approve($record);
                        self::audit($record, 'approve');
                    }),
                Action::make('reject')
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->visible(fn (UserRemoteRegistration $record): bool => $record->isHeld())
                    ->requiresConfirmation()
                    ->modalDescription('No trial is created. The person is not emailed.')
                    ->action(function (UserRemoteRegistration $record): void {
                        app(RegistrationGate::class)->reject($record);
                        self::audit($record, 'reject');
                    }),
            ])
            ->toolbarActions([]);
    }

    private static function audit(UserRemoteRegistration $record, string $decision): void
    {
        activity('audit')
            ->performedOn($record)
            ->causedBy(Auth::user())
            ->withProperties(['action' => "filament.registration_{$decision}"])
            ->log("Held registration: {$decision} (admin UI)");
    }

    #[\Override]
    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    #[\Override]
    public static function canCreate(): bool
    {
        return false;
    }

    #[\Override]
    public static function canEdit(Model $record): bool
    {
        return false;
    }

    #[\Override]
    public static function getPages(): array
    {
        return [
            'index' => ListUserRemoteRegistrations::route('/'),
            'view' => ViewUserRemoteRegistration::route('/{record}'),
        ];
    }
}
