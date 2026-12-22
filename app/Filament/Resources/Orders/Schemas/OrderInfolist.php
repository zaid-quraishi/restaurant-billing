<?php

namespace App\Filament\Resources\Orders\Schemas;

use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;

class OrderInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Order')
                    ->columns(4)
                    ->schema([
                        TextEntry::make('id')
                            ->label('Order #'),
                        TextEntry::make('type')
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => match ($state) {
                                'dine_in' => 'Dine-in',
                                'takeaway' => 'Takeaway',
                                default => $state,
                            })
                            ->color(fn (string $state): string => $state === 'dine_in' ? 'info' : 'gray'),
                        TextEntry::make('status')
                            ->badge()
                            ->color(fn (string $state): string => match ($state) {
                                'open' => 'warning',
                                'paid' => 'success',
                                'void' => 'danger',
                                default => 'gray',
                            }),
                        TextEntry::make('kitchen_status')
                            ->label('Kitchen')
                            ->badge()
                            ->color(fn (?string $state): string => $state === 'ready' ? 'success' : 'gray'),
                    ]),

                Section::make('Items')
                    ->schema([
                        RepeatableEntry::make('items')
                            ->hiddenLabel()
                            ->schema([
                                Grid::make(12)
                                    ->schema([
                                        TextEntry::make('name')
                                            ->hiddenLabel()
                                            ->columnSpan(6)
                                            ->weight('medium')
                                            ->helperText(fn (Model $record): ?string => (float) $record->gst_rate > 0
                                                ? 'GST '.rtrim(rtrim(number_format((float) $record->gst_rate, 2), '0'), '.').'%'
                                                : null),
                                        TextEntry::make('qty')
                                            ->hiddenLabel()
                                            ->columnSpan(2)
                                            ->alignCenter()
                                            ->formatStateUsing(fn ($state): string => '× '.$state),
                                        TextEntry::make('unit_price')
                                            ->hiddenLabel()
                                            ->columnSpan(2)
                                            ->alignEnd()
                                            ->formatStateUsing(fn ($state): string => '₹'.number_format((float) $state, 2)),
                                        TextEntry::make('line_total')
                                            ->hiddenLabel()
                                            ->columnSpan(2)
                                            ->alignEnd()
                                            ->weight('bold')
                                            ->formatStateUsing(fn ($state): string => '₹'.number_format((float) $state, 2)),
                                    ]),
                            ]),
                    ]),

                Section::make('Removed items')
                    ->visible(fn (Model $record): bool => $record->removedItems()->exists())
                    ->schema([
                        RepeatableEntry::make('removedItems')
                            ->hiddenLabel()
                            ->columns(4)
                            ->schema([
                                TextEntry::make('name')->hiddenLabel()
                                    ->formatStateUsing(fn (string $state, Model $record): string => "{$record->qty} × {$state}"),
                                TextEntry::make('line_total')->hiddenLabel()->money('INR'),
                                TextEntry::make('canceller.name')->hiddenLabel()->placeholder('Unknown'),
                                TextEntry::make('cancelled_at')->hiddenLabel()->dateTime('d M Y, g:i A'),
                            ]),
                    ]),

                Section::make('Bill')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('subtotal')
                            ->formatStateUsing(fn ($state): string => '₹'.number_format((float) $state, 2)),
                        TextEntry::make('tax')
                            ->label('GST')
                            ->formatStateUsing(fn ($state): string => '₹'.number_format((float) $state, 2)),
                        TextEntry::make('discount')
                            // Display-layer cap, same as receipt.blade.php — never shrinks the
                            // stored value, only what's shown for a bill discounted past 100%.
                            ->formatStateUsing(fn ($state, Model $record): string => '− ₹'.number_format(min((float) $state, (float) $record->subtotal), 2))
                            ->color('warning')
                            ->visible(fn (Model $record): bool => min((float) $record->discount, (float) $record->subtotal) > 0),
                        TextEntry::make('total')
                            ->size('lg')
                            ->weight('bold')
                            ->color('success')
                            ->formatStateUsing(fn ($state): string => '₹'.number_format((float) $state, 2)),
                    ]),

                Section::make('Table & Customer')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('table.name')
                            ->label('Table')
                            ->placeholder('—')
                            ->formatStateUsing(fn (Model $record): string => $record->table
                                ? trim($record->table->name.' · '.($record->table->area ?? ''), ' ·')
                                : '—'),
                        TextEntry::make('customer.name')
                            ->label('Customer')
                            ->placeholder('Walk-in'),
                        TextEntry::make('customer.phone')
                            ->label('Phone')
                            ->placeholder('—')
                            ->icon('heroicon-o-phone'),
                        TextEntry::make('customer.loyalty_points')
                            ->label('Loyalty points')
                            ->placeholder('—')
                            ->badge()
                            ->color('info')
                            ->visible(fn (Model $record): bool => $record->customer !== null),
                    ]),

                Section::make('Payment & Timeline')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('payment_mode')
                            ->label('Payment')
                            ->badge()
                            ->formatStateUsing(fn (?string $state): string => $state ? strtoupper($state) : 'Unpaid')
                            ->color(fn (?string $state): string => $state ? 'success' : 'gray'),
                        TextEntry::make('created_at')
                            ->label('Placed')
                            ->dateTime('d M Y, g:i A'),
                        TextEntry::make('paid_at')
                            ->label('Paid')
                            ->dateTime('d M Y, g:i A')
                            ->placeholder('—'),
                        TextEntry::make('void_reason')
                            ->label('Void reason')
                            ->color('danger')
                            ->columnSpanFull()
                            ->visible(fn (Model $record): bool => $record->status === 'void'),
                    ]),
            ]);
    }
}
