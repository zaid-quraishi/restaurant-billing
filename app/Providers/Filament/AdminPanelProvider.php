<?php

namespace App\Providers\Filament;

use App\Http\Middleware\SecurityHeaders;
use App\Models\Setting;
use Filament\Enums\ThemeMode;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->login()
            ->passwordReset()
            // The in-app bell: persistent, unlike the Notification::make() toasts.
            ->databaseNotifications()
            ->brandName(fn (): string => Setting::current()->upi_name ?: 'POS')
            // The generated, accent-coloured owner icon; evaluated per request.
            ->favicon(fn (): string => route('app.icon', ['role' => 'owner', 'size' => 32]))
            ->defaultThemeMode(ThemeMode::Light)
            ->darkMode(false)
            // Self-hosted: @fonts in filament/theme.blade.php ships the font files.
            ->font('Karla', provider: LocalFontProvider::class)
            // Boot-time default. The owner's chosen accent is applied per request by the
            // render hook below, because the panel is built before a database is needed.
            ->colors([
                'primary' => Color::hex('#ef6c1a'),
                'gray' => Color::Stone,
            ])
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): string => view('filament.theme')->render())
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): string => static::accentStyleTag())
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                // The panel builds its own stack instead of using the `web` group.
                SecurityHeaders::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }

    // Overrides Filament's --primary-* variables with the owner's accent. The
    // inline <style> lands after Filament's own in HEAD_END, so it wins the
    // cascade. A missing or invalid accent leaves the ->colors() default in place.
    private static function accentStyleTag(): string
    {
        $accent = Setting::current()->accent_color;

        if (! $accent || ! preg_match('/^#[0-9a-f]{6}$/i', $accent)) {
            return '';
        }

        $vars = collect(Color::hex($accent))
            ->map(fn (string $value, int $shade): string => "--primary-{$shade}:{$value}")
            ->implode(';');

        return "<style>:root{{$vars}}</style>";
    }
}
