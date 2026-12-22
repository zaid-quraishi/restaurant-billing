<?php

namespace App\Filament\Resources\Users\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Hash;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255),
                // Owner signs in by email; staff sign in by username (no inbox to
                // verify a shared till with) — see AuthController::login. Only the
                // one the role actually uses is required.
                TextInput::make('email')
                    ->email()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true)
                    ->required(fn (Get $get): bool => $get('role') === 'owner')
                    ->helperText('Required for Owner — used to sign in to this admin panel.'),
                TextInput::make('username')
                    ->maxLength(255)
                    ->unique(ignoreRecord: true)
                    ->required(fn (Get $get): bool => $get('role') !== 'owner')
                    ->helperText("Used to sign in to the till/floor/kitchen screens — staff don't need an email."),
                Select::make('role')
                    ->options([
                        'owner' => 'Owner',
                        'cashier' => 'Cashier',
                        'kitchen' => 'Kitchen',
                        'waiter' => 'Waiter',
                    ])
                    ->default('cashier')
                    ->required()
                    ->live()
                    ->helperText('Cashier runs the POS till, Waiter takes floor orders, Kitchen sees the KDS. Owner gets full admin access.'),
                TextInput::make('password')
                    ->password()
                    ->revealable()
                    ->minLength(8)
                    ->required(fn (string $operation): bool => $operation === 'create')
                    ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? Hash::make($state) : null)
                    ->dehydrated(fn (?string $state): bool => filled($state))
                    ->helperText(fn (string $operation): string => $operation === 'create'
                        ? 'Share this with the staff member. Only you can set staff passwords — they sign in to the till/floor/kitchen screens, not this admin panel.'
                        : 'Leave blank to keep their current password.'),
            ]);
    }
}
