<?php

namespace App\Filament\Resources\Queries;

use App\Filament\Resources\Queries\Pages\ManageQueries;
use App\Models\Query;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class QueryResource extends Resource
{
    protected static ?string $model = Query::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static ?string $navigationLabel = 'Queries';

    protected static ?string $recordTitleAttribute = 'name';

    public static function getNavigationBadge(): ?string
    {
        $count = Query::whereNull('handled_at')->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required(),
                TextInput::make('email')
                    ->label('Email address')
                    ->email(),
                TextInput::make('phone')
                    ->tel(),
                Textarea::make('message')
                    ->required()
                    ->columnSpanFull(),
                DateTimePicker::make('handled_at'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')
                    ->label('Received')
                    ->since()
                    ->dateTimeTooltip()
                    ->sortable(),
                TextColumn::make('name')
                    ->weight('bold')
                    ->description(fn (Query $r): ?string => $r->phone ?: $r->email)
                    ->searchable(),
                TextColumn::make('message')
                    ->limit(70)
                    ->tooltip(fn (Query $r): string => $r->message)
                    ->wrap()
                    ->searchable(),
                TextColumn::make('handled_at')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn ($state): string => $state ? 'Handled' : 'New')
                    ->color(fn ($state): string => $state ? 'success' : 'warning')
                    ->default(null),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                //
            ])
            ->recordActions([
                Action::make('toggleHandled')
                    ->label(fn (Query $r): string => $r->handled_at ? 'Mark new' : 'Mark handled')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color(fn (Query $r): string => $r->handled_at ? 'gray' : 'success')
                    ->action(fn (Query $r) => $r->update(['handled_at' => $r->handled_at ? null : now()])),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageQueries::route('/'),
        ];
    }
}
