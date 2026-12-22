<?php

namespace App\Filament\Resources\RestaurantTables\Schemas;

use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class RestaurantTableForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required(),
                TextInput::make('area'),
                Toggle::make('is_active')
                    ->required()
                    ->default(true),
            ]);
    }
}
