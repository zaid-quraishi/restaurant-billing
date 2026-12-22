{{--
    Shared head tags for every installable screen: manifest, theme colour, icons, fonts.
    Pass the role key from config/apps.php: @include('partials.pwa-meta', ['app' => 'cashier']).
--}}
@php
    $app ??= 'storefront';
    $__pwaAccent = \App\Models\Setting::current()->accent_color ?: '#ef6c1a';
@endphp
@fonts
<link rel="manifest" href="{{ route('pwa.manifest.role', ['role' => $app]) }}">
<meta name="theme-color" content="{{ $__pwaAccent }}">
<link rel="apple-touch-icon" href="{{ route('app.icon', ['role' => $app, 'size' => 192]) }}">
<link rel="icon" href="{{ route('app.icon', ['role' => $app, 'size' => 32]) }}">
@auth
    <meta name="user-role" content="{{ auth()->user()->role }}">
@endauth
