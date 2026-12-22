<?php

namespace App\Filament\Resources\Categories\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class CategoryForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required(),
                Select::make('station')
                    ->options(['Kitchen' => 'Kitchen', 'Tandoor' => 'Tandoor', 'Bar' => 'Bar', 'Dessert' => 'Dessert', 'Chinese' => 'Chinese'])
                    ->default('Kitchen')
                    ->required()
                    ->helperText('KOT for this category prints to / shows on this station'),
                TextInput::make('position')
                    ->required()
                    ->numeric()
                    ->default(0),
                Toggle::make('is_active')
                    ->required()
                    ->default(true),
            ]);
    }
}
