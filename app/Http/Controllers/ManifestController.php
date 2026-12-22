<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use Illuminate\Http\JsonResponse;

// Web app manifest per role, so each staff screen and the storefront can be installed
// as its own branded app. Built per request because the owner can change the accent at
// any time; the icons themselves are cached by IconController.
class ManifestController extends Controller
{
    public function show(string $role = 'storefront'): JsonResponse
    {
        $app = config("apps.{$role}");
        abort_unless($app, 404);

        $s = Setting::current();
        $restaurant = $s->upi_name ?: 'Our Kitchen';
        $accent = $s->accent_color ?: '#ef6c1a'; // saffron default, mirrors app.css --color-brand-500

        $manifest = [
            'name' => "{$restaurant} · {$app['name']}",
            'short_name' => $app['name'],
            'description' => $s->tagline ?: "{$restaurant} — order online",
            'start_url' => $app['start_url'],
            'scope' => '/',
            'display' => 'standalone',
            // Both fields intentionally track the owner's accent — theme_color colours the
            // OS/browser chrome, background_color paints the splash screen underneath the icon.
            'theme_color' => $accent,
            'background_color' => $accent,
            'icons' => [
                ['src' => route('app.icon', ['role' => $role, 'size' => 192]), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any maskable'],
                ['src' => route('app.icon', ['role' => $role, 'size' => 512]), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any maskable'],
            ],
        ];

        return response()->json($manifest)->header('Content-Type', 'application/manifest+json');
    }
}
