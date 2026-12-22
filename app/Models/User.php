<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasAvatar;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

#[Fillable(['name', 'email', 'username', 'password', 'role'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements FilamentUser, HasAvatar
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    // Only owners may reach the Filament admin panel.
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->role === 'owner';
    }

    // Drawn inline: Filament's default avatar provider sends staff names to a third party.
    public function getFilamentAvatarUrl(): ?string
    {
        $initials = Str::of($this->name ?: 'User')->explode(' ')->filter()->take(2)
            ->map(fn (string $word): string => mb_strtoupper(mb_substr($word, 0, 1)))->implode('');

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" fill="#ef6c1a"/>'
            .'<text x="32" y="41" font-family="sans-serif" font-size="26" font-weight="700" fill="#fff" text-anchor="middle">'
            .e($initials).'</text></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    // Where this user lands after login.
    public function homeRoute(): string
    {
        return match ($this->role) {
            'cashier' => '/pos',
            'kitchen' => '/kds',
            'waiter' => '/captain',
            default => '/admin',
        };
    }
}
