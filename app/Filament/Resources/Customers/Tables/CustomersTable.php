<?php

namespace App\Filament\Resources\Customers\Tables;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CustomersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->withCount('orders')
                ->withSum(['orders as total_spent' => fn (Builder $q) => $q->where('status', 'paid')], 'total')
                ->withMax(['orders as last_visit' => fn (Builder $q) => $q->where('status', 'paid')], 'paid_at'))
            ->defaultSort('loyalty_points', 'desc')
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable()
                    ->weight('semibold'),
                TextColumn::make('phone')
                    ->searchable()
                    ->icon('heroicon-m-phone'),
                TextColumn::make('loyalty_points')
                    ->label('Loyalty')
                    ->badge()
                    ->color('warning')
                    ->sortable(),
                TextColumn::make('orders_count')
                    ->label('Orders')
                    ->badge()
                    ->color('gray')
                    ->sortable(),
                TextColumn::make('total_spent')
                    ->label('Total spent')
                    ->money('INR')
                    ->sortable()
                    ->placeholder('₹0.00'),
                TextColumn::make('last_visit')
                    ->label('Last visit')
                    ->dateTime('d M Y, g:i A')
                    ->sortable()
                    ->placeholder('Never'),
                TextColumn::make('created_at')
                    ->label('Added')
                    ->dateTime('d M Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
