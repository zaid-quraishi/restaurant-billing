<?php

namespace App\Filament\Resources\Customers\Schemas;

use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class CustomerInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Customer')
                    ->columns(3)
                    ->schema([
                        TextEntry::make('name')
                            ->weight('bold'),
                        TextEntry::make('phone')
                            ->icon('heroicon-m-phone'),
                        TextEntry::make('loyalty_points')
                            ->label('Loyalty points')
                            ->badge()
                            ->color('warning'),
                    ]),
                Section::make('Recent orders')
                    ->schema([
                        RepeatableEntry::make('orders')
                            ->hiddenLabel()
                            ->columns(4)
                            ->schema([
                                TextEntry::make('uuid')
                                    ->label('Order')
                                    ->formatStateUsing(fn (?string $state): string => '#'.substr((string) $state, 0, 8)),
                                TextEntry::make('status')
                                    ->badge()
                                    ->color(fn (string $state): string => match ($state) {
                                        'paid' => 'success',
                                        'void' => 'danger',
                                        default => 'warning',
                                    }),
                                TextEntry::make('total')
                                    ->money('INR'),
                                TextEntry::make('created_at')
                                    ->label('Date')
                                    ->dateTime('d M Y, g:i A'),
                            ])
                            ->placeholder('No orders yet.'),
                    ]),
            ]);
    }
}
