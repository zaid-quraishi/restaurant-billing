<?php

namespace App\Filament\Resources\MenuItems\Schemas;

use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class MenuItemForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('category_id')
                    ->relationship('category', 'name')
                    ->required(),
                TextInput::make('name')
                    ->required(),
                TextInput::make('shortcode')
                    ->helperText('Short code for fast billing'),
                TextInput::make('price')
                    ->required()
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(99999.99)
                    ->default(0)
                    ->prefix('₹'),
                TextInput::make('gst_rate')
                    ->required()
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(100)
                    ->default(5)
                    ->suffix('%'),
                Toggle::make('is_veg')
                    ->default(true),
                Toggle::make('is_active')
                    ->default(true),
                Textarea::make('description')
                    ->columnSpanFull(),
                FileUpload::make('image_path')
                    ->label('Photo')
                    ->image()
                    // Raster only: ->image() alone allows image/svg+xml, and an SVG
                    // served from this origin can run script (stored XSS).
                    ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])
                    ->disk('public')
                    ->directory('menu')
                    ->imageEditor()
                    ->maxSize(2048)
                    ->helperText('Shown on the customer website menu. PNG, JPG or WEBP, up to 2 MB.')
                    ->columnSpanFull(),
                Repeater::make('variations')
                    ->relationship()
                    ->schema([
                        TextInput::make('name')
                            ->placeholder('Half / Full / Large')
                            ->required(),
                        TextInput::make('price')
                            ->required()
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(99999.99)
                            ->default(0)
                            ->prefix('₹'),
                    ])
                    ->columns(2)
                    ->orderColumn('position')
                    ->itemLabel(fn (array $state): ?string => $state['name'] ?? null)
                    ->addActionLabel('Add variation')
                    ->columnSpanFull(),
                Repeater::make('recipeItems')
                    ->relationship()
                    ->schema([
                        Select::make('ingredient_id')
                            ->relationship('ingredient', 'name')
                            ->required(),
                        TextInput::make('qty')
                            ->numeric()
                            ->required()
                            ->helperText('Consumed per 1 unit sold'),
                    ])
                    ->columns(2)
                    ->addActionLabel('Add recipe ingredient')
                    ->columnSpanFull(),
            ]);
    }
}
