<?php

namespace App\Filament\Resources\MenuItems\Tables;

use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class MenuItemsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('image_url')
                    ->label('Photo')
                    ->getStateUsing(fn ($record) => $record->image_url)
                    ->square(),
                TextColumn::make('category.name')
                    ->label('Category')
                    ->searchable(),
                TextColumn::make('name')
                    ->searchable(),
                TextColumn::make('shortcode')
                    ->searchable(),
                TextColumn::make('price')
                    ->money('INR')
                    ->sortable(),
                TextColumn::make('gst_rate')
                    ->label('GST %')
                    ->numeric()
                    ->sortable(),
                IconColumn::make('is_veg')
                    ->boolean(),
                IconColumn::make('is_active')
                    ->boolean(),
                TextColumn::make('position')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->reorderable('position')
            ->defaultSort('position')
            ->filters([
                SelectFilter::make('category_id')
                    ->label('Category')
                    ->relationship('category', 'name'),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->emptyStateHeading('No menu yet')
            ->emptyStateDescription('Import your menu with AI from a photo of your printed menu, or add your first dish manually.')
            ->emptyStateIcon(Heroicon::OutlinedRectangleStack)
            ->emptyStateActions([
                Action::make('importMenu')
                    ->label('Import menu with AI')
                    ->icon(Heroicon::OutlinedSparkles)
                    ->url('/menu-import'),
                CreateAction::make()
                    ->label('Add a dish manually'),
            ]);
    }
}
