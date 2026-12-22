<?php

namespace App\Providers;

use App\Models\Setting;
use App\Support\PaperSize;
use Filament\Auth\Http\Responses\Contracts\LogoutResponse;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Signing out of the admin panel lands on the shared staff login, not
        // Filament's own login page.
        $this->app->bind(LogoutResponse::class, fn () => new class implements LogoutResponse
        {
            public function toResponse($request): RedirectResponse
            {
                return redirect('/login');
            }
        });
    }

    public function boot(): void
    {
        // Behind a TLS-terminating proxy the app sees http; force https in
        // production so asset()/@vite URLs aren't blocked as mixed content.
        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        // Debug mode in production leaks stack traces and env values to any visitor.
        if ($this->app->isProduction() && config('app.debug')) {
            logger()->critical('APP_DEBUG is true in production — stack traces are exposed to visitors.');
        }

        // Staff passwords are short, readable phrases (see OnboardingController), so
        // login is limited per account + IP, and per IP so one address cannot spray
        // many accounts.
        RateLimiter::for('login', fn ($request) => [
            Limit::perMinute(5)->by(Str::lower((string) $request->input('login')).'|'.$request->ip()),
            Limit::perMinute(30)->by($request->ip()),
        ]);

        // Every paper document gets $paper without each controller remembering to
        // pass it, so no print view can silently ignore the shop's paper width.
        View::composer(['kot', 'receipt', 'transactions-print'], function ($view) {
            $view->with('paper', PaperSize::resolve(
                request()->query('paper'),
                Setting::current()->paper_size?->value,
            ));
        });
    }
}
