<?php

namespace App\Filament\Resources\Users\Tables;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable(),
                TextColumn::make('email')
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('username')
                    ->placeholder('—')
                    ->searchable(),
                TextColumn::make('role')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ucfirst($state))
                    ->color(fn (string $state): string => match ($state) {
                        'owner' => 'primary',
                        'cashier' => 'success',
                        'kitchen' => 'warning',
                        'waiter' => 'info',
                        default => 'gray',
                    }),
                TextColumn::make('created_at')
                    ->label('Added')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('role')
                    ->options([
                        'owner' => 'Owner',
                        'cashier' => 'Cashier',
                        'kitchen' => 'Kitchen',
                        'waiter' => 'Waiter',
                    ]),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('deactivate')
                    ->label('Deactivate')
                    ->icon(Heroicon::OutlinedLockClosed)
                    ->color('danger')
                    ->visible(fn (Model $record): bool => $record->id !== Auth::id())
                    ->requiresConfirmation()
                    ->modalHeading('Deactivate staff account')
                    ->modalDescription('Immediately locks this account out by resetting their password to a random value nobody knows. Use Edit to give them a new password to bring them back.')
                    ->action(fn (Model $record) => $record->update(['password' => Hash::make(Str::random(40))])),
                DeleteAction::make()
                    ->visible(fn (Model $record): bool => $record->id !== Auth::id()),
            ])
            // No bulk delete here on purpose — staff accounts are access control,
            // not menu data; a stray "select all" shouldn't be able to wipe the team.
            ->emptyStateHeading('No staff added yet')
            ->emptyStateDescription('Add your cashiers, waiters and kitchen staff so they can log in to their own screens.')
            ->emptyStateIcon(Heroicon::OutlinedUsers)
            ->emptyStateActions([
                CreateAction::make()
                    ->label('Add staff member'),
            ]);
    }
}
